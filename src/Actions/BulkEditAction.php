<?php

declare(strict_types=1);

namespace Tabula\Actions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tabula\Support\FriendlyValidationMessages;

/**
 * Declarative bulk edit action validating and applying only checked allowlisted fields in input.fields.
 *
 * @template TRow of Model = Model
 *
 * @extends BulkAction<TRow>
 */
class BulkEditAction extends BulkAction
{
    protected ?Closure $saveRowUsingCallback = null;

    public static function make(string $key = 'bulk_edit', ?string $label = 'Bulk Edit'): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void
    {
        $this->icon = 'pencil-square';

        $this->handle(function (Collection $rows, array $input, Request $request, ActionContext $context): ActionResult {
            /** @var array<string, mixed> $changes */
            $changes = is_array($input['fields'] ?? null) ? $input['fields'] : [];

            foreach ($rows as $row) {
                if (! $row instanceof Model) {
                    continue;
                }

                if ($this->saveRowUsingCallback !== null) {
                    ($this->saveRowUsingCallback)($row, $changes, $request, $context);
                } else {
                    $row->forceFill($changes)->save();
                }
            }

            return ActionResult::success("Updated {$rows->count()} records.")
                ->clearSelection()
                ->refreshTable();
        });
    }

    public function saveRowUsing(Closure $callback): static
    {
        $this->saveRowUsingCallback = $callback;

        return $this;
    }

    /**
     * Validate only the checked fields present in input.fields against the allowlisted BulkEditFields.
     *
     * @param  array<string, mixed>  $rawInput
     * @param  list<string>|null  $validateOnly
     * @return array{fields: array<string, mixed>}
     */
    public function validateInput(array $rawInput, Request $request, ?array $validateOnly = null): array
    {
        $envelopeRules = [
            'fields' => ['required', 'array', 'min:1'],
        ];
        $envelopeAttributes = [
            'fields' => 'fields',
        ];
        $bulkFieldsRequired = FriendlyValidationMessages::line(
            'bulk_fields_required',
            'Please choose at least one field to update.',
        );
        $envelopeMessages = FriendlyValidationMessages::forRules(
            $envelopeRules,
            [
                'fields.required' => $bulkFieldsRequired,
                'fields.array' => $bulkFieldsRequired,
                'fields.min.array' => $bulkFieldsRequired,
            ],
            $envelopeAttributes,
        );
        $envelopeValidator = Validator::make($rawInput, $envelopeRules, $envelopeMessages, $envelopeAttributes);

        if ($envelopeValidator->fails()) {
            throw ValidationException::withMessages([
                'input.fields' => $envelopeValidator->errors()->get('fields'),
            ]);
        }

        /** @var array<string, mixed> $submittedFields */
        $submittedFields = $rawInput['fields'];

        $fieldsByName = [];

        foreach ($this->fields as $field) {
            $fieldsByName[$field->getName()] = $field;
        }

        $unknownErrors = [];

        foreach (array_keys($submittedFields) as $fieldName) {
            if (! isset($fieldsByName[(string) $fieldName])) {
                $unknownErrors["input.fields.{$fieldName}"] = ["Field [{$fieldName}] is not allowed for bulk editing."];
            }
        }

        if ($unknownErrors !== []) {
            throw ValidationException::withMessages($unknownErrors);
        }

        $selectedFieldObjects = [];

        foreach (array_keys($submittedFields) as $fieldName) {
            $selectedFieldObjects[] = $fieldsByName[(string) $fieldName];
        }

        $normalizedValidateOnly = null;

        if ($validateOnly !== null && $validateOnly !== []) {
            $normalizedValidateOnly = array_map(static function (string $key): string {
                if (str_starts_with($key, 'input.fields.')) {
                    return substr($key, 13);
                }

                if (str_starts_with($key, 'fields.')) {
                    return substr($key, 7);
                }

                return $key;
            }, $validateOnly);
        }

        $validatedFields = ActionField::validateFields(
            fields: $selectedFieldObjects,
            rawInput: $submittedFields,
            request: $request,
            errorPrefix: 'input.fields',
            validateOnly: $normalizedValidateOnly,
        );

        return ['fields' => $validatedFields];
    }

    /**
     * @param  array<string, mixed>  $validatedInput
     * @return list<string>
     */
    public function extractChangedAttributes(array $validatedInput): array
    {
        $fields = $validatedInput['fields'] ?? [];

        return is_array($fields) ? array_values(array_map('strval', array_keys($fields))) : [];
    }
}
