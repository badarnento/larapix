<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Larapix\Core\Http\FormRequest;

final class VerifyOtpRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email'],
            'otp' => ['required', 'string', 'size:6'],
            'turnstile_token' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
