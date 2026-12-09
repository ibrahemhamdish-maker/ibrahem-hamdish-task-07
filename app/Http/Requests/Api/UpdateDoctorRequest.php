<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class UpdateDoctorRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $doctor = $this->route('doctor');

        return [
            'name' => 'sometimes|required|string|max:120',
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:190',
                Rule::unique('users', 'email')->ignore($doctor?->user_id),
            ],
            'phone' => 'sometimes|nullable|string|max:30',
            'specialty_ids' => 'sometimes|required|array|min:1',
            'specialty_ids.*' => 'integer|distinct|exists:specialties,id',
            'consultation_minutes' => 'sometimes|required|integer|between:10,180',
            'bio' => 'sometimes|nullable|string|max:5000',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
