<?php

namespace App\Http\Requests\Api;

class PermissionIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['search' => 'sometimes|string|max:100'];
    }
}
