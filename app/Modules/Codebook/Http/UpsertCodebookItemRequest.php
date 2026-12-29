<?php

declare(strict_types=1);

namespace App\Modules\Codebook\Http;

use Larapix\Core\Http\FormRequest;

final class UpsertCodebookItemRequest extends FormRequest
{
    /**
     * @return array<string, string|list<string>>
     */
    public function rules(): array
    {
        $isCreate = strtoupper($this->request->getMethod()) === 'POST';

        return [
            'code' => $isCreate ? ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/'] : ['sometimes', 'string', 'max:64'],
            'label' => $isCreate ? ['required', 'string', 'max:150'] : ['sometimes', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'sort_order' => ['sometimes', 'integer', 'min:-1000000', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
