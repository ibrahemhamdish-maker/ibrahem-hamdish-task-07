<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class UpdateRoleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $role = $this->route('role');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('roles', 'name')->ignore($role?->id),
            ],
            'permissions' => 'sometimes|array',
            'permissions.*' => 'string|distinct|exists:permissions,name',
        ];
    }
}
