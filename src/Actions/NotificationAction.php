<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Action preset sending a Laravel Notification to the row model or resolved Notifiable recipient(s).
 *
 * @template TRow of mixed = mixed
 *
 * @extends Action<TRow>
 */
class NotificationAction extends Action
{
    protected Closure|string|null $notificationResolver = null;

    protected ?Closure $recipientResolver = null;

    protected function setUp(): void
    {
        $this->icon = 'bell';

        $this->handle(function (mixed $target, array $input, Request $request, ActionContext $context): ActionResult {
            $items = $target instanceof Collection ? $target : new Collection($target !== null ? [$target] : []);
            $sentCount = 0;

            foreach ($items as $row) {
                $recipient = $this->recipientResolver !== null
                    ? ($this->recipientResolver)($row, $request, $input)
                    : $row;

                if ($recipient === null) {
                    continue;
                }

                $notification = $this->buildNotification($row, $input, $request, $context);

                if ($notification === null) {
                    continue;
                }

                Notification::send($recipient, $notification);
                $sentCount += $recipient instanceof Collection || is_array($recipient)
                    ? count($recipient)
                    : 1;
            }

            return ActionResult::success("Sent {$sentCount} notification(s).")
                ->clearSelection()
                ->noRefresh();
        });
    }

    /**
     * @param  class-string|Closure(mixed, array<string, mixed>, Request, ActionContext): object  $notification
     */
    public function notification(Closure|string $notification): static
    {
        $this->notificationResolver = $notification;

        return $this;
    }

    public function to(Closure $recipientResolver): static
    {
        $this->recipientResolver = $recipientResolver;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function buildNotification(mixed $row, array $input, Request $request, ActionContext $context): ?object
    {
        if ($this->notificationResolver === null) {
            return null;
        }

        if ($this->notificationResolver instanceof Closure) {
            $resolved = ($this->notificationResolver)($row, $input, $request, $context);

            return is_object($resolved) ? $resolved : null;
        }

        return Container::getInstance()->make($this->notificationResolver, [
            'row' => $row,
            'input' => $input,
            'request' => $request,
        ]);
    }
}
