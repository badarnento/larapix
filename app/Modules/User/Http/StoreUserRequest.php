<?php

declare(strict_types=1);

namespace App\Modules\User\Http;

use Closure;
use Larapix\Core\Http\FormRequest;

final class StoreUserRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'password' => [
                'required',
                'string',
                'min:8',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('The ' . $attribute . ' must not exceed 72 bytes.');
                    }
                },
            ],
        ];
    }
}
