<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Lightweight order notification sent to a Notifiable demo user without requiring external services.
 */
final class DemoOrderNotice extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Order $order,
        public readonly string $notice = 'Order workflow update',
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Order Notice: {$this->order->order_number}")
            ->line("Order {$this->order->order_number} for {$this->order->customer_name} triggered a notification.")
            ->line($this->notice);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'order_id' => $this->order->id,
            'order_number' => $this->order->order_number,
            'notice' => $this->notice,
        ];
    }
}
