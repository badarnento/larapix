<?php

declare(strict_types=1);

namespace App\Modules\Codebook\Http;

use Larapix\Core\Http\FormRequest;

final class UpsertCodebookSetRequest extends FormRequest
{
    /**
     * @return array<string, string|list<string>>
     */
    public function rules(): array
    {
        $isCreate = strtoupper($this->request->getMethod()) === 'POST';

        return [
            'code' => $isCreate ? ['required', 'string', 'max:64', 'regex:/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/'] : ['sometimes', 'string', 'max:64'],
            'name' => $isCreate ? ['required', 'string', 'max:120'] : ['sometimes', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
