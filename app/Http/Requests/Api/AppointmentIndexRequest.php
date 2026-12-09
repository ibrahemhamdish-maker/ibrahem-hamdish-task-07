<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Carbon;

class AppointmentIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => 'sometimes|string|in:pending,confirmed,arrived,completed,cancelled,absent',
            'from' => 'sometimes|date',
            'to' => 'sometimes|date',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $from = $this->input('from');
            $to = $this->input('to');

            if ($from && $to
                && ! $validator->errors()->has('from')
                && ! $validator->errors()->has('to')
                && Carbon::parse($to)->lt(Carbon::parse($from))) {
                $validator->errors()->add('to', 'تاريخ النهاية يجب ألا يسبق تاريخ البداية.');
            }
        }];
    }
}
