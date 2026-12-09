<?php

namespace App\Http\Requests\Api;

class StoreDoctorRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'password' => 'required|string|min:10',
            'specialty_ids' => 'required|array|min:1',
            'specialty_ids.*' => 'integer|distinct|exists:specialties,id',
            'consultation_minutes' => 'required|integer|between:10,180',
            'bio' => 'nullable|string|max:5000',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
