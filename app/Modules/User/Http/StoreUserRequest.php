<?php

declare(strict_types=1);

namespace App\Modules\User\Http;

use Larapi\Core\Http\FormRequest;

final class StoreUserRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ];
    }
}
