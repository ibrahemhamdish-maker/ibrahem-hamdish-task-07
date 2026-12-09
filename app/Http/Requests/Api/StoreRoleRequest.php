<?php

namespace App\Http\Requests\Api;

class StoreRoleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:100|unique:roles,name',
            'permissions' => 'sometimes|array',
            'permissions.*' => 'string|distinct|exists:permissions,name',
        ];
    }
}
