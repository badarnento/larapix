<?php

declare(strict_types=1);

namespace App\Modules\User\Http;

use Larapix\Core\Http\FormRequest;

final class UpdateUserRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'email' => ['sometimes', 'email', 'max:190'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
