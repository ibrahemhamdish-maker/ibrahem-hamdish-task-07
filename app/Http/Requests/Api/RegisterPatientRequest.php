<?php

namespace App\Http\Requests\Api;

class RegisterPatientRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email:rfc|max:190|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:10|confirmed',
        ];
    }
}
