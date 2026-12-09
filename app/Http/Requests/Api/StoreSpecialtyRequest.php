<?php

namespace App\Http\Requests\Api;

class StoreSpecialtyRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:150|unique:specialties,name',
            'description' => 'nullable|string|max:5000',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
