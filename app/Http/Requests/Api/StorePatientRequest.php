<?php

namespace App\Http\Requests\Api;

class StorePatientRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:10',
            'date_of_birth' => 'nullable|date|before:today',
            'gender' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:2000',
        ];
    }
}
