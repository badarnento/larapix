<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Closure;
use Larapix\Core\Http\FormRequest;

final class ChangePasswordRequest extends FormRequest
{
    public function rules(): array
    {
        $maxBytes = static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && strlen($value) > 72) {
                $fail('The ' . $attribute . ' must not exceed 72 bytes.');
            }
        };

        return [
            'current_password' => ['required', 'string', $maxBytes],
            'new_password' => ['required', 'string', 'min:8', 'different:current_password', $maxBytes],
        ];
    }
}
