<?php

namespace App\Http\Requests\Api;

class CancelAppointmentRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['reason' => 'nullable|string|max:1000'];
    }
}
