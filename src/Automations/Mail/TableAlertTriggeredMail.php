<?php

declare(strict_types=1);

namespace Tabula\Automations\Mail;

use Illuminate\Mail\Mailable;
use Tabula\Automations\AlertDeliveryPayload;

/**
 * Default inline HTML Mailable for threshold and delta table alert notifications.
 */
class TableAlertTriggeredMail extends Mailable
{
    public function __construct(
        public readonly AlertDeliveryPayload $payload,
    ) {}

    public function build(): self
    {
        $name = $this->payload->alert->name;
        $tableName = $this->payload->table->name();
        $metricLabel = $this->payload->metric->label;
        $valueStr = $this->payload->formattedValue ?? ($this->payload->currentValue !== null ? (string) $this->payload->currentValue : 'N/A');
        $threshold = (string) $this->payload->alert->condition->threshold;
        $operator = $this->payload->alert->condition->operator->label();

        $subjectKey = $this->payload->isRecovery
            ? 'tabula::tabula.alerts.mail.resolved_subject'
            : 'tabula::tabula.alerts.mail.triggered_subject';

        $subject = trans($subjectKey, ['name' => $name]);
        $statusText = $this->payload->isRecovery ? 'recovered' : 'triggered';

        $html = '<p>Threshold alert <strong>'.e($name).'</strong> on <code>'.e($tableName).'</code> '.$statusText.'.</p>'
            .'<p><strong>'.e($metricLabel).'</strong>: '.e($valueStr).' (condition: '.e($operator).' '.e($threshold).')</p>';

        return $this->subject($subject)->html($html);
    }
}
