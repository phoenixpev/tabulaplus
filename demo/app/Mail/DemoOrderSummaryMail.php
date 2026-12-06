<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Safe demo Mailable rendering an order summary via Laravel's configured mailer (log/array).
 */
final class DemoOrderSummaryMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly string $note = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Order Summary: {$this->order->order_number}",
        );
    }

    public function content(): Content
    {
        $orderNumber = e($this->order->order_number);
        $customer = e($this->order->customer_name);
        $status = e($this->order->status->value);
        $amount = number_format($this->order->amount_cents / 100, 2).' '.e($this->order->currency);
        $noteHtml = $this->note !== '' ? '<p>Note: '.e($this->note).'</p>' : '';

        return new Content(
            htmlString: "<h1>Order {$orderNumber}</h1><p>Customer: {$customer}</p><p>Status: {$status}</p><p>Total: {$amount}</p>{$noteHtml}",
        );
    }
}
