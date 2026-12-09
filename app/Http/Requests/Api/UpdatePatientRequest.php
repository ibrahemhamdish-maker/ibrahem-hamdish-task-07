<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class UpdatePatientRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $patient = $this->route('patient');

        return [
            'name' => 'sometimes|required|string|max:120',
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:190',
                Rule::unique('users', 'email')->ignore($patient?->user_id),
            ],
            'phone' => 'sometimes|nullable|string|max:30',
            'date_of_birth' => 'sometimes|nullable|date|before:today',
            'gender' => 'sometimes|nullable|string|max:20',
            'address' => 'sometimes|nullable|string|max:2000',
        ];
    }
}
