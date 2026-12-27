<?php

declare(strict_types=1);

namespace App\Modules\Auth\Http;

use Larapix\Core\Http\FormRequest;

final class SyncUserRolesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', 'max:80'],
        ];
    }
}
