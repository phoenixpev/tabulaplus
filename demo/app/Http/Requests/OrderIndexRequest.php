<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Queries\OrderTableQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderIndexRequest extends FormRequest
{
    /** @var string */
    protected $redirectRoute = 'orders.index';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['search', 'status', 'category', 'sort', 'direction'] as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);

            if (is_string($value)) {
                $value = $field === 'search' ? trim($value) : $value;
                $normalized[$field] = $value === '' ? null : $value;
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(OrderStatus::values())],
            'category' => ['nullable', 'string', Rule::in(OrderCategory::values())],
            'sort' => ['nullable', 'string', Rule::in(OrderTableQuery::ALLOWED_SORT_COLUMNS)],
            'direction' => ['nullable', 'string', Rule::in(OrderTableQuery::ALLOWED_DIRECTIONS)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', Rule::in(OrderTableQuery::ALLOWED_PER_PAGE)],
        ];
    }

    /**
     * @return array{
     *     page: int,
     *     per_page: int,
     *     sort: string,
     *     direction: string,
     *     search: string,
     *     status: string,
     *     category: string,
     * }
     */
    public function normalizedQuery(): array
    {
        $validated = $this->validated();

        return [
            'page' => (int) ($validated['page'] ?? 1),
            'per_page' => (int) ($validated['per_page'] ?? 10),
            'sort' => (string) ($validated['sort'] ?? 'ordered_at'),
            'direction' => (string) ($validated['direction'] ?? 'desc'),
            'search' => (string) ($validated['search'] ?? ''),
            'status' => (string) ($validated['status'] ?? ''),
            'category' => (string) ($validated['category'] ?? ''),
        ];
    }
}
