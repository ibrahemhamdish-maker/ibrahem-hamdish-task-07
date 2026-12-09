<?php

namespace App\Http\Requests\Api;

class StoreDoctorScheduleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'day_of_week' => 'required|integer|between:0,6',
            'starts_at' => 'required|date_format:H:i',
            'ends_at' => 'required|date_format:H:i|after:starts_at',
            'slot_minutes' => 'required|integer|between:10,180',
            'effective_from' => 'nullable|date',
            'effective_until' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
