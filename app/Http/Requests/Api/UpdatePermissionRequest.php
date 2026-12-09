<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class UpdatePermissionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $permission = $this->route('permission');

        return [
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('permissions', 'name')->ignore($permission?->id),
            ],
        ];
    }
}
