<?php

namespace App\Http\Requests\Api;

class UpdateDoctorScheduleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'day_of_week' => 'sometimes|required|integer|between:0,6',
            'starts_at' => 'sometimes|required|date_format:H:i',
            'ends_at' => 'sometimes|required|date_format:H:i',
            'slot_minutes' => 'sometimes|required|integer|between:10,180',
            'effective_from' => 'sometimes|nullable|date',
            'effective_until' => 'sometimes|nullable|date',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
