<?php

namespace App\Http\Requests\Api;

class UpsertMedicalRecordRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'diagnosis' => 'required|string|max:10000',
            'treatment' => 'required|string|max:10000',
            'prescription' => 'nullable|string|max:10000',
            'notes' => 'nullable|string|max:10000',
        ];
    }
}
