<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Security\PolicyResolver;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;

final class UnauthorizedMessageResolverTest extends TestCase
{
    public function test_resolves_clear_guest_vs_authenticated_messages_with_and_without_action(): void
    {
        $guestRequest = Request::create('/orders', 'GET');
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));

        $this->assertSame(
            'Sign in required: guests do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($guestRequest),
        );
        $this->assertSame(
            'Sign in required: guests do not have permission to export data.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'export data'),
        );
        $this->assertSame(
            'Sign in required: guests do not have permission to save or manage views.',
            UnauthorizedMessageResolver::resolve(null, 'save or manage views'),
        );

        $this->assertSame(
            'You do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($userRequest),
        );
        $this->assertSame(
            'You do not have permission to export data.',
            UnauthorizedMessageResolver::resolve($userRequest, 'export data'),
        );
    }

    public function test_preserves_custom_exception_message_and_replaces_generic_laravel_placeholders(): void
    {
        $guestRequest = Request::create('/orders', 'POST');
        $userRequest = Request::create('/orders', 'POST');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 7]));

        $customException = new AuthorizationException('Custom manager approval is required for orders over $10,000.');
        $genericLaravel = new AuthorizationException('This action is unauthorized.');
        $genericShort = new AuthorizationException('Unauthorized.');
        $genericTabula = new AuthorizationException('You do not have permission to perform this action.');

        $this->assertSame(
            'Custom manager approval is required for orders over $10,000.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'execute this action', $customException),
        );
        $this->assertSame(
            'Custom manager approval is required for orders over $10,000.',
            UnauthorizedMessageResolver::resolve($userRequest, 'execute this action', $customException),
        );

        $this->assertSame(
            'Sign in required: guests do not have permission to execute this action.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'execute this action', $genericLaravel),
        );
        $this->assertSame(
            'You do not have permission to execute this action.',
            UnauthorizedMessageResolver::resolve($userRequest, 'execute this action', $genericShort),
        );
        $this->assertSame(
            'You do not have permission to execute this action.',
            UnauthorizedMessageResolver::resolve($userRequest, 'execute this action', $genericTabula),
        );
    }

    public function test_policy_resolver_preserves_custom_response_deny_message_and_clears_between_calls(): void
    {
        Gate::policy(ResolverTestOrderModel::class, ResolverDenyPolicy::class);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return ResolverTestOrderModel::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };

        $guestRequest = Request::create('/orders', 'GET');
        $config = $table->resolveConfig();

        $inspection = PolicyResolver::inspectTable($table, $config, $guestRequest);
        $this->assertFalse($inspection['allowed']);
        $this->assertSame('Fiscal close freeze: table access requires sign-in.', $inspection['message']);
        $this->assertSame(
            'Fiscal close freeze: table access requires sign-in.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'view this table'),
        );

        // Consuming once clears the stored denial so subsequent calls do not leak stale reasons.
        $this->assertNull(PolicyResolver::consumeLastDenialMessage($guestRequest));
        $this->assertSame(
            'Sign in required: guests do not have permission to post comments.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'post comments'),
        );

        // Memoized hit on authorizeTable() still exposes the custom Response::deny() message,
        // and a subsequent boolean false check clears it cleanly.
        $this->assertFalse(PolicyResolver::authorizeTable($table, $config, $guestRequest));
        $this->assertSame(
            'Fiscal close freeze: table access requires sign-in.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'view this table'),
        );

        $this->assertFalse(PolicyResolver::allows($guestRequest, $config, $table, 'delete'));
        $this->assertSame(
            'Sign in required: guests do not have permission to delete records.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'delete records'),
        );
    }

    public function test_falls_back_safely_when_vendor_lang_lacks_new_keys_or_uses_old_placeholder(): void
    {
        $guestRequest = Request::create('/orders', 'GET');
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 3]));

        // Simulate a published vendor translation file overriding tabula.errors.* with legacy Laravel wording
        // and missing action_unauthorized / guest_* keys.
        Lang::addLines([
            'tabula.errors.unauthorized' => 'This action is unauthorized.',
            'tabula.errors.action_unauthorized' => 'tabula::tabula.errors.action_unauthorized',
            'tabula.errors.guest_unauthorized' => '',
            'tabula.errors.guest_action_unauthorized' => 'tabula::tabula.errors.guest_action_unauthorized',
        ], 'en', 'tabula');

        $this->assertSame(
            'Sign in required: guests do not have permission to upload attachments.',
            UnauthorizedMessageResolver::resolve($guestRequest, 'upload attachments'),
        );
        $this->assertSame(
            'Sign in required: guests do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($guestRequest),
        );
        $this->assertSame(
            'You do not have permission to upload attachments.',
            UnauthorizedMessageResolver::resolve($userRequest, 'upload attachments'),
        );
        $this->assertSame(
            'You do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($userRequest),
        );
    }

    public function test_exception_factory_resolves_message_and_preserves_previous_exception(): void
    {
        $guestRequest = Request::create('/orders', 'POST');
        $previous = new AuthorizationException('This action is unauthorized.', 403);

        $wrapped = UnauthorizedMessageResolver::exception($guestRequest, 'merge records', $previous);

        $this->assertInstanceOf(AuthorizationException::class, $wrapped);
        $this->assertSame(
            'Sign in required: guests do not have permission to merge records.',
            $wrapped->getMessage(),
        );
        $this->assertSame($previous, $wrapped->getPrevious());
    }

    public function test_whitespace_action_and_non_english_missing_keys_fall_back_safely(): void
    {
        $guestRequest = Request::create('/orders', 'GET');
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 9]));

        $this->assertSame(
            'Sign in required: guests do not have permission to perform this action.',
            UnauthorizedMessageResolver::resolve($guestRequest, "   \t\n  "),
        );

        $originalLocale = app()->getLocale();
        $originalFallback = config('app.fallback_locale');

        try {
            app()->setLocale('fr');
            config()->set('app.fallback_locale', 'de');

            Lang::addLines([
                'tabula.errors.unauthorized' => 'Acces refuse.',
                'tabula.errors.guest_unauthorized' => 'Connexion requise.',
                'tabula.errors.action_unauthorized' => 'tabula::tabula.errors.action_unauthorized',
                'tabula.errors.guest_action_unauthorized' => 'tabula::tabula.errors.guest_action_unauthorized',
            ], 'fr', 'tabula');

            $this->assertSame(
                'Connexion requise.',
                UnauthorizedMessageResolver::resolve($guestRequest, 'export data'),
            );
            $this->assertSame(
                'Acces refuse.',
                UnauthorizedMessageResolver::resolve($userRequest, 'export data'),
            );
        } finally {
            app()->setLocale($originalLocale);
            config()->set('app.fallback_locale', $originalFallback);
        }
    }

    public function test_policy_before_and_gate_define_response_deny_reasons_are_captured(): void
    {
        Gate::policy(ResolverTestOrderModel::class, ResolverBeforeDenyPolicy::class);
        Gate::define('resolver-gate-ability', static function (mixed $user = null): AccessResponse {
            return AccessResponse::deny('Gate hook blocked export due to DLP rule.');
        });

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return ResolverTestOrderModel::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('id'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->usePolicy();
            }
        };

        $config = $table->resolveConfig();
        $userRequest = Request::create('/orders', 'GET');
        $userRequest->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 5]));

        $this->assertFalse(PolicyResolver::authorizeTable($table, $config, $userRequest));
        $this->assertSame(
            'Audit embargo active: policy::before denied access.',
            UnauthorizedMessageResolver::resolve($userRequest, 'view this table'),
        );

        $this->assertFalse(PolicyResolver::allows($userRequest, $config, $table, 'resolver-gate-ability'));
        $this->assertSame(
            'Gate hook blocked export due to DLP rule.',
            UnauthorizedMessageResolver::resolve($userRequest, 'export data'),
        );
    }
}

final class ResolverTestOrderModel extends Model {}

final class ResolverDenyPolicy
{
    public function viewAny(mixed $user = null): AccessResponse
    {
        return AccessResponse::deny('Fiscal close freeze: table access requires sign-in.');
    }

    public function delete(mixed $user = null, ?ResolverTestOrderModel $model = null): bool
    {
        return false;
    }
}

final class ResolverBeforeDenyPolicy
{
    public function before(mixed $user = null, string $ability = ''): AccessResponse
    {
        return AccessResponse::deny('Audit embargo active: policy::before denied access.');
    }

    public function viewAny(mixed $user = null): bool
    {
        return true;
    }
}
