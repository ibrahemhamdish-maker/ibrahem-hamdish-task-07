<?php

namespace App\Http\Requests\Api;

class DoctorDirectoryRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'specialty_id' => 'sometimes|integer|exists:specialties,id',
        ];
    }
}
