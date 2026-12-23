<?php

declare(strict_types=1);

namespace Tabula\Automations\Mail;

use Illuminate\Mail\Mailable;
use Tabula\Automations\RowTriggerDeliveryPayload;

/**
 * Default inline HTML Mailable for row-trigger automation notifications.
 */
class RowTriggerFiredMail extends Mailable
{
    public function __construct(
        public readonly RowTriggerDeliveryPayload $payload,
    ) {}

    public function build(): self
    {
        $title = $this->payload->title ?? $this->payload->triggerLabel;
        $tableName = $this->payload->table->name();
        $event = $this->payload->event;
        $subject = $title;

        $html = '<p>Row trigger <strong>'.e($this->payload->triggerLabel).'</strong> fired on '
            .'<code>'.e($tableName).'</code> (event: <code>'.e($event).'</code>).</p>';

        if ($this->payload->message !== null && $this->payload->message !== '') {
            $html .= '<p>'.e($this->payload->message).'</p>';
        }

        if ($this->payload->rowSummary !== []) {
            $html .= '<ul>';
            foreach ($this->payload->rowSummary as $field => $value) {
                $display = match (true) {
                    is_bool($value) => $value ? 'true' : 'false',
                    $value === null => '—',
                    default => (string) $value,
                };
                $html .= '<li><strong>'.e($field).'</strong>: '.e($display).'</li>';
            }
            $html .= '</ul>';
        }

        return $this->subject($subject)->html($html);
    }
}
