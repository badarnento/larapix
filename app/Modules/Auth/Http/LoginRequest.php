<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Larapix\Core\Http\FormRequest;

final class LoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:1'],
            'turnstile_token' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
