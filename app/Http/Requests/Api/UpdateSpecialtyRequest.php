<?php

namespace App\Http\Requests\Api;

use Illuminate\Validation\Rule;

class UpdateSpecialtyRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $specialty = $this->route('specialty');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:150',
                Rule::unique('specialties', 'name')->ignore($specialty?->id),
            ],
            'description' => 'sometimes|nullable|string|max:5000',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
