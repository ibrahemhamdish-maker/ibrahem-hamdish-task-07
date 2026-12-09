<?php

namespace App\Http\Requests\Api;

class RoleIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'search' => 'sometimes|string|max:100',
            'permission' => 'sometimes|string|exists:permissions,name',
        ];
    }
}
