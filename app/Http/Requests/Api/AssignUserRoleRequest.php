<?php

namespace App\Http\Requests\Api;

class AssignUserRoleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['role' => 'required|string|exists:roles,name'];
    }
}
