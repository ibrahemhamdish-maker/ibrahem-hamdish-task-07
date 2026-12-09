<?php

namespace App\Http\Requests\Api;

class StoreAppointmentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'patient_id' => 'required|exists:patients,id',
            'doctor_id' => 'required|exists:doctors,id',
            'starts_at' => 'required|date|after:now',
            'reason' => 'nullable|string|max:500',
            'specialty_id' => 'nullable|integer|exists:specialties,id',
        ];
    }
}
