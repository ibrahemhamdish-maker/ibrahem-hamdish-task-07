<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Patient extends Model
{
    protected $fillable = [
        'user_id',
        'date_of_birth',
        'gender',
        'address',
        'is_booking_restricted',
        'restricted_until',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'is_booking_restricted' => 'boolean',
            'restricted_until' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }
}
