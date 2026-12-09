<?php

namespace App\Http\Requests\Api;

class DoctorAvailabilityRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'date' => 'required|date|after_or_equal:today',
            'patient_id' => 'sometimes|integer|exists:patients,id',
        ];
    }
}
