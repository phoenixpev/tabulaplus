<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tabula\Contracts\RecipientResolver;

/**
 * Encapsulates self-only vs allowlisted team recipient validation and runtime target resolution.
 */
final readonly class RecipientPolicy
{
    /** @var list<string> */
    public array $allowedDomains;

    public int $maxRecipients;

    /**
     * @param  list<string>  $allowedDomains
     * @param  (Closure(string, Request): bool)|null  $validateRecipient
     * @param  RecipientResolver|class-string<RecipientResolver>|null  $recipientResolver
     */
    public function __construct(
        public bool $allowTeamRecipients = false,
        array $allowedDomains = [],
        int $maxRecipients = 5,
        public ?Closure $validateRecipient = null,
        public RecipientResolver|string|null $recipientResolver = null,
        public ?string $tenantScope = null,
    ) {
        $normalized = [];

        foreach ($allowedDomains as $domain) {
            $clean = strtolower(ltrim(trim($domain), '@'));

            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        $this->allowedDomains = array_values(array_unique($normalized));
        $this->maxRecipients = max(1, min(25, $maxRecipients));
    }

    public function resolveRecipientResolver(): ?RecipientResolver
    {
        if ($this->recipientResolver instanceof RecipientResolver) {
            return $this->recipientResolver;
        }

        $container = Container::getInstance();

        if (is_string($this->recipientResolver) && $this->recipientResolver !== '') {
            $resolved = $container->make($this->recipientResolver);

            return $resolved instanceof RecipientResolver ? $resolved : null;
        }

        if ($container->bound(RecipientResolver::class)) {
            $resolved = $container->make(RecipientResolver::class);

            return $resolved instanceof RecipientResolver ? $resolved : null;
        }

        return null;
    }

    public function isAllowedEmailDomain(string $email): bool
    {
        if ($this->allowedDomains === []) {
            return false;
        }

        $atPos = strrpos($email, '@');

        if ($atPos === false) {
            return false;
        }

        $domain = strtolower(substr($email, $atPos + 1));

        return $domain !== '' && in_array($domain, $this->allowedDomains, true);
    }

    /**
     * Validate standard email / user:<id> / 'self' recipients for built-in Mail and Notification channels.
     *
     * @param  list<string>  $recipients
     * @return list<string>
     */
    public function validateStandardRecipients(array $recipients, Request $request): array
    {
        $clean = $this->normalizeList($recipients);

        if (! $this->allowTeamRecipients) {
            if ($clean === [] || $clean === ['self']) {
                return ['self'];
            }

            throw ValidationException::withMessages([
                'recipients' => ['Team recipients are disabled; only delivery to your own account is permitted.'],
            ]);
        }

        if ($clean === []) {
            return ['self'];
        }

        if (count($clean) > $this->maxRecipients) {
            throw ValidationException::withMessages([
                'recipients' => ["No more than {$this->maxRecipients} recipients are allowed."],
            ]);
        }

        $normalized = [];

        foreach ($clean as $entry) {
            if ($entry === 'self') {
                $this->assertPassesCustomValidator($entry, $request);
                $normalized[] = 'self';

                continue;
            }

            if (str_starts_with($entry, 'user:')) {
                $userId = substr($entry, 5);

                if ($userId === '') {
                    throw ValidationException::withMessages([
                        'recipients' => ['Invalid user recipient identifier.'],
                    ]);
                }

                $resolver = $this->resolveRecipientResolver();

                if ($resolver === null) {
                    throw ValidationException::withMessages([
                        'recipients' => ['User recipients are not configured for this table.'],
                    ]);
                }

                if ($resolver->resolveUser($userId, $this->tenantScope, $request) === null) {
                    throw ValidationException::withMessages([
                        'recipients' => ["Recipient [{$entry}] is not available in this tenant scope."],
                    ]);
                }

                $this->assertPassesCustomValidator($entry, $request);
                $normalized[] = "user:{$userId}";

                continue;
            }

            if (str_contains($entry, "\r") || str_contains($entry, "\n") || filter_var($entry, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages([
                    'recipients' => ["Recipient [{$entry}] is not a valid email address."],
                ]);
            }

            if (! $this->isAllowedEmailDomain($entry)) {
                throw ValidationException::withMessages([
                    'recipients' => ["Email recipient [{$entry}] is not in an allowed domain."],
                ]);
            }

            $this->assertPassesCustomValidator($entry, $request);
            $normalized[] = strtolower($entry);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Resolve and defensively re-filter delivery targets from the freshly loaded owner and policy at runtime.
     *
     * @param  list<string>  $recipients
     * @return list<array{email: ?string, notifiable: ?object}>
     */
    public function resolveDeliveryTargets(array $recipients, Authenticatable $owner, Request $request): array
    {
        $clean = $this->normalizeList($recipients);

        if (! $this->allowTeamRecipients) {
            $clean = ['self'];
        } elseif ($clean === []) {
            $clean = ['self'];
        } else {
            $clean = array_slice($clean, 0, $this->maxRecipients);
        }

        $targets = [];
        $seen = [];

        foreach ($clean as $entry) {
            if ($entry === 'self') {
                if (! $this->passesCustomValidator($entry, $request)) {
                    continue;
                }

                $email = self::extractEmailFromOwner($owner);
                $key = 'owner:'.(string) $owner->getAuthIdentifier();

                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $targets[] = [
                        'email' => $email,
                        'notifiable' => $owner,
                    ];
                }

                continue;
            }

            if (str_starts_with($entry, 'user:')) {
                $userId = substr($entry, 5);

                if ($userId === '' || ! $this->passesCustomValidator($entry, $request)) {
                    continue;
                }

                $resolved = $this->resolveRecipientResolver()?->resolveUser($userId, $this->tenantScope, $request);

                if ($resolved === null) {
                    continue;
                }

                if ($resolved instanceof Authenticatable) {
                    $email = self::extractEmailFromOwner($resolved);
                    $key = 'user:'.$userId;

                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = [
                            'email' => $email,
                            'notifiable' => $resolved,
                        ];
                    }
                } elseif (is_string($resolved) && filter_var($resolved, FILTER_VALIDATE_EMAIL) !== false) {
                    $lower = strtolower($resolved);
                    $key = 'email:'.$lower;

                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $targets[] = [
                            'email' => $lower,
                            'notifiable' => null,
                        ];
                    }
                }

                continue;
            }

            if (filter_var($entry, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }

            if (! $this->isAllowedEmailDomain($entry) || ! $this->passesCustomValidator($entry, $request)) {
                continue;
            }

            $lower = strtolower($entry);
            $key = 'email:'.$lower;

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $targets[] = [
                    'email' => $lower,
                    'notifiable' => null,
                ];
            }
        }

        return $targets;
    }

    public static function extractEmailFromOwner(Authenticatable $owner): ?string
    {
        if (method_exists($owner, 'routeNotificationFor')) {
            $routed = $owner->routeNotificationFor('mail');

            if (is_string($routed) && trim($routed) !== '') {
                return trim($routed);
            }
        }

        $email = $owner->email ?? null;

        if (is_string($email) && trim($email) !== '') {
            return trim($email);
        }

        if (method_exists($owner, 'getEmailForVerification')) {
            $verified = $owner->getEmailForVerification();

            if (is_string($verified) && trim($verified) !== '') {
                return trim($verified);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $recipients
     * @return list<string>
     */
    private function normalizeList(array $recipients): array
    {
        $clean = [];

        foreach ($recipients as $item) {
            $trimmed = trim((string) $item);

            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }

    private function assertPassesCustomValidator(string $recipient, Request $request): void
    {
        if (! $this->passesCustomValidator($recipient, $request)) {
            throw ValidationException::withMessages([
                'recipients' => ["Recipient [{$recipient}] is not authorized for delivery."],
            ]);
        }
    }

    private function passesCustomValidator(string $recipient, Request $request): bool
    {
        if ($this->validateRecipient === null) {
            return true;
        }

        return (bool) ($this->validateRecipient)($recipient, $request);
    }
}
