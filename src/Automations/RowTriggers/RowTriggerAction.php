<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers;

use InvalidArgumentException;
use Tabula\Enums\RowTriggerActionType;

/**
 * Immutable declarative action primitive executed when a row trigger matches.
 */
final readonly class RowTriggerAction
{
    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $recipients
     */
    private function __construct(
        public RowTriggerActionType $type,
        public ?string $column = null,
        public mixed $value = null,
        public ?string $actionKey = null,
        public array $input = [],
        public ?string $chainKey = null,
        public ?string $note = null,
        public ?string $channel = null,
        public array $recipients = [],
        public ?string $title = null,
        public ?string $message = null,
    ) {}

    public static function assignColumn(string $column, mixed $value): self
    {
        $trimmed = trim($column);
        if ($trimmed === '') {
            throw new InvalidArgumentException('RowTriggerAction::assignColumn requires a non-empty column name.');
        }

        return new self(
            type: RowTriggerActionType::AssignColumn,
            column: $trimmed,
            value: $value,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function runAction(string $actionKey, array $input = []): self
    {
        $trimmed = trim($actionKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('RowTriggerAction::runAction requires a non-empty action key.');
        }

        return new self(
            type: RowTriggerActionType::RunAction,
            actionKey: $trimmed,
            input: $input,
        );
    }

    public static function escalateApproval(string $chainKey, ?string $note = null): self
    {
        $trimmed = trim($chainKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('RowTriggerAction::escalateApproval requires a non-empty chain key.');
        }

        return new self(
            type: RowTriggerActionType::EscalateApproval,
            chainKey: $trimmed,
            note: $note,
        );
    }

    /**
     * @param  list<string>  $recipients
     */
    public static function deliver(
        string $channel,
        array $recipients,
        ?string $title = null,
        ?string $message = null,
    ): self {
        $normalizedChannel = strtolower(trim($channel));
        if ($normalizedChannel === '') {
            throw new InvalidArgumentException('RowTriggerAction::deliver requires a non-empty channel key.');
        }

        $cleanRecipients = [];
        foreach ($recipients as $recipient) {
            $trimmed = trim((string) $recipient);
            if ($trimmed !== '' && ! in_array($trimmed, $cleanRecipients, true)) {
                $cleanRecipients[] = $trimmed;
            }
        }

        return new self(
            type: RowTriggerActionType::Deliver,
            channel: $normalizedChannel,
            recipients: $cleanRecipients,
            title: $title,
            message: $message,
        );
    }

    /**
     * Human-readable summary used by test_row_trigger dry-run responses and run audit logs.
     */
    public function describe(): string
    {
        return match ($this->type) {
            RowTriggerActionType::AssignColumn => sprintf(
                'Set %s = %s',
                (string) $this->column,
                is_scalar($this->value) ? (is_bool($this->value) ? ($this->value ? 'true' : 'false') : (string) $this->value) : get_debug_type($this->value),
            ),
            RowTriggerActionType::RunAction => sprintf('Run action %s', (string) $this->actionKey),
            RowTriggerActionType::EscalateApproval => sprintf('Escalate approval chain %s', (string) $this->chainKey),
            RowTriggerActionType::Deliver => sprintf(
                'Deliver via %s to %s',
                (string) $this->channel,
                $this->recipients !== [] ? implode(', ', $this->recipients) : '(none)',
            ),
        };
    }

    /**
     * @return array{type: string, summary: string}
     */
    public function toDryRunArray(): array
    {
        return [
            'type' => $this->type->value,
            'summary' => $this->describe(),
        ];
    }
}
