<?php

namespace App\Http\Requests\Api;

class StorePermissionRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['name' => 'required|string|max:150|unique:permissions,name'];
    }
}
