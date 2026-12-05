<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DemoPersonaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'persona' => ['required', 'string', Rule::in(['admin', 'manager', 'viewer', 'guest'])],
        ];
    }

    public function persona(): string
    {
        return (string) $this->validated('persona');
    }
}
