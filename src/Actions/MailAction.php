<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Action preset sending or queuing a Laravel Mailable to resolved email addresses or recipients.
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class MailAction extends Action
{
    protected Closure|string|null $mailableResolver = null;

    protected Closure|string|null $recipientResolver = null;

    protected bool $queueMail = false;

    protected function setUp(): void
    {
        $this->icon = 'envelope';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $items = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);
            $sentCount = 0;

            foreach ($items as $row) {
                $recipient = $this->resolveRecipient($row, $input, $request);

                if ($recipient === null || $recipient === '') {
                    continue;
                }

                $mailable = $this->buildMailable($row, $input, $request, $context);

                if (! $mailable instanceof Mailable) {
                    continue;
                }

                $pending = Mail::to($recipient);

                if ($this->queueMail) {
                    $pending->queue($mailable);
                } else {
                    $pending->send($mailable);
                }

                $sentCount++;
            }

            return ActionResult::success("Sent {$sentCount} email(s).")
                ->clearSelection()
                ->noRefresh();
        });
    }

    /**
     * @param  class-string<Mailable>|Closure(mixed, array<string, mixed>, Request, ActionContext): Mailable  $mailable
     */
    public function mailable(Closure|string $mailable): static
    {
        $this->mailableResolver = $mailable;

        return $this;
    }

    public function to(Closure|string $recipient): static
    {
        $this->recipientResolver = $recipient;

        return $this;
    }

    public function queued(bool $queue = true): static
    {
        $this->queueMail = $queue;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveRecipient(mixed $row, array $input, Request $request): mixed
    {
        if ($this->recipientResolver instanceof Closure) {
            return ($this->recipientResolver)($row, $input, $request);
        }

        if (is_string($this->recipientResolver)) {
            if (str_contains($this->recipientResolver, '@') && data_get($row, $this->recipientResolver) === null) {
                return $this->recipientResolver;
            }

            return data_get($row, $this->recipientResolver);
        }

        return data_get($row, 'email') ?? $row;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function buildMailable(mixed $row, array $input, Request $request, ActionContext $context): mixed
    {
        if ($this->mailableResolver === null) {
            return null;
        }

        if ($this->mailableResolver instanceof Closure) {
            return ($this->mailableResolver)($row, $input, $request, $context);
        }

        return Container::getInstance()->make($this->mailableResolver, [
            'row' => $row,
            'input' => $input,
            'request' => $request,
        ]);
    }
}
