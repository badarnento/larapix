<?php

declare(strict_types=1);

namespace App\Modules\SystemSettings\Http;

use Larapix\Core\Http\FormRequest;

final class UpsertSystemSettingRequest extends FormRequest
{
    /**
     * @return array<string, string|list<string>>
     */
    public function rules(): array
    {
        return [
            'value' => ['present', 'nullable'],
            'value_type' => ['required', 'string', 'in:string,integer,float,boolean,json'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_public' => ['sometimes', 'boolean'],
            'is_encrypted' => ['sometimes', 'boolean'],
            'allow_encryption_downgrade' => ['sometimes', 'boolean'],
        ];
    }
}
