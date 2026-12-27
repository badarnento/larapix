<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Larapix\Core\Http\FormRequest;

final class ChangePasswordRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:128'],
            'new_password' => ['required', 'string', 'min:8', 'max:128', 'different:current_password'],
        ];
    }
}
