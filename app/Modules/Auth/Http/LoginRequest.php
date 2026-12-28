<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Closure;
use Larapix\Core\Http\FormRequest;

final class LoginRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'password' => [
                'required',
                'string',
                'min:1',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('The ' . $attribute . ' must not exceed 72 bytes.');
                    }
                },
            ],
            'turnstile_token' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
