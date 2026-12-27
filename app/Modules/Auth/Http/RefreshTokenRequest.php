<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Larapix\Core\Http\FormRequest;

final class RefreshTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'refresh_token' => ['nullable', 'string', 'min:32', 'max:256'],
        ];
    }
}
