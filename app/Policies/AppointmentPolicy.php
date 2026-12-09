<?php

namespace App\Policies;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    public function view(User $user, Appointment $appointment): bool
    {
        if ($user->hasAnyRole(['admin', 'receptionist'])) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return (int) $appointment->doctor?->user_id === (int) $user->id;
        }

        if ($user->hasRole('patient')) {
            return (int) $appointment->patient?->user_id === (int) $user->id;
        }

        return false;
    }

    public function viewMedicalRecord(User $user, Appointment $appointment): bool
    {
        if ($user->hasRole('admin')) {
            return true;
        }

        if ($user->hasRole('doctor')) {
            return (int) $appointment->doctor?->user_id === (int) $user->id;
        }

        if ($user->hasRole('patient')) {
            return (int) $appointment->patient?->user_id === (int) $user->id
                && $appointment->status === AppointmentStatus::Completed->value;
        }

        return false;
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        if ($user->hasAnyRole(['admin', 'receptionist'])) {
            return true;
        }

        return $user->hasRole('patient')
            && (int) $appointment->patient?->user_id === (int) $user->id;
    }

    public function confirm(User $user, Appointment $appointment): bool
    {
        return $user->hasAnyRole(['admin', 'receptionist']);
    }

    public function checkIn(User $user, Appointment $appointment): bool
    {
        return $user->hasAnyRole(['admin', 'receptionist']);
    }

    public function updateMedicalRecord(User $user, Appointment $appointment): bool
    {
        return $user->hasRole('doctor')
            && (int) $appointment->doctor?->user_id === (int) $user->id;
    }
}
