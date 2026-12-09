<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    public function book(
        Patient $patient,
        Doctor $doctor,
        Carbon $startsAt,
        User $actor,
        ?string $reason = null,
        ?int $specialtyId = null,
    ): Appointment {
        return DB::transaction(function () use ($patient, $doctor, $startsAt, $actor, $reason, $specialtyId) {
            // Lock both resources so simultaneous requests cannot reserve the same time.
            $lockedDoctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $lockedPatient = Patient::query()->lockForUpdate()->findOrFail($patient->id);

            if (! $lockedDoctor->is_active || ! $lockedDoctor->user?->is_active) {
                throw ValidationException::withMessages([
                    'doctor_id' => 'الطبيب غير متاح حالياً.',
                ]);
            }

            if (! $lockedPatient->user?->is_active) {
                throw ValidationException::withMessages([
                    'patient_id' => 'حساب المريض غير نشط ولا يمكن حجز موعد له.',
                ]);
            }

            if ($lockedPatient->is_booking_restricted) {
                $restrictionIsActive = $lockedPatient->restricted_until === null
                    || $lockedPatient->restricted_until->isFuture();
                $isStaffBooking = $actor->hasAnyRole(['admin', 'receptionist']);

                // A restricted patient cannot self-book, but reception and admin may
                // still create an appointment on the patient's behalf.
                if ($restrictionIsActive && ! $isStaffBooking) {
                    throw ValidationException::withMessages([
                        'patient_id' => 'الحساب مقيّد مؤقتاً من الحجز الذاتي بسبب الغياب المتكرر. يمكن لموظف الاستقبال أو المدير الحجز للمريض.',
                    ]);
                }

                // Expired restrictions are cleared automatically. Active restrictions
                // remain in place when staff books for the patient.
                if (! $restrictionIsActive) {
                    $lockedPatient->update([
                        'is_booking_restricted' => false,
                        'restricted_until' => null,
                    ]);
                }
            }

            $specialtyId ??= $lockedDoctor->specialty_id;
            $specialty = $specialtyId === null
                ? null
                : Specialty::query()->lockForUpdate()->find($specialtyId);
            $hasSpecialty = $specialty !== null
                && $specialty->is_active
                && $lockedDoctor->specialties()->whereKey($specialty->id)->exists();

            if (! $hasSpecialty) {
                throw ValidationException::withMessages([
                    'specialty_id' => 'التخصص المحدد غير نشط أو غير مرتبط بهذا الطبيب.',
                ]);
            }

            if ($startsAt->lte(now())) {
                throw ValidationException::withMessages([
                    'starts_at' => 'لا يمكن حجز موعد في الماضي أو في الوقت الحالي.',
                ]);
            }

            $endsAt = $startsAt->copy()->addMinutes((int) $lockedDoctor->consultation_minutes);

            $schedule = $lockedDoctor->schedules()
                ->where('day_of_week', $startsAt->dayOfWeek)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $startsAt->toDateString()))
                ->where(fn ($query) => $query->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>=', $startsAt->toDateString()))
                ->get()
                ->first(fn ($item) => $startsAt->format('H:i:s') >= $item->starts_at
                    && $endsAt->format('H:i:s') <= $item->ends_at);

            if (! $schedule) {
                throw ValidationException::withMessages([
                    'starts_at' => 'الوقت خارج جدول دوام الطبيب.',
                ]);
            }

            $scheduleStart = Carbon::parse(
                $startsAt->toDateString().' '.$schedule->starts_at,
                $startsAt->timezone,
            );
            $offsetMinutes = $scheduleStart->diffInMinutes($startsAt, false);

            if ($offsetMinutes < 0
                || (int) $offsetMinutes % (int) $schedule->slot_minutes !== 0
                || $startsAt->second !== 0) {
                throw ValidationException::withMessages([
                    'starts_at' => 'وقت الموعد لا يطابق فترات الحجز المعتمدة.',
                ]);
            }

            $doctorHasConflict = Appointment::query()
                ->where('doctor_id', $lockedDoctor->id)
                ->whereIn('status', [
                    AppointmentStatus::Pending->value,
                    AppointmentStatus::Confirmed->value,
                    AppointmentStatus::Arrived->value,
                ])
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->exists();

            if ($doctorHasConflict) {
                throw ValidationException::withMessages([
                    'starts_at' => 'هذا الوقت محجوز بالفعل لدى الطبيب.',
                ]);
            }

            $patientHasConflict = Appointment::query()
                ->where('patient_id', $lockedPatient->id)
                ->whereIn('status', [
                    AppointmentStatus::Pending->value,
                    AppointmentStatus::Confirmed->value,
                    AppointmentStatus::Arrived->value,
                ])
                ->where('starts_at', '<', $endsAt)
                ->where('ends_at', '>', $startsAt)
                ->exists();

            if ($patientHasConflict) {
                throw ValidationException::withMessages([
                    'starts_at' => 'لدى المريض موعد آخر يتعارض مع هذا الوقت.',
                ]);
            }

            return Appointment::create([
                'patient_id' => $lockedPatient->id,
                'doctor_id' => $lockedDoctor->id,
                'specialty_id' => $specialtyId,
                'created_by' => $actor->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => $actor->hasAnyRole(['admin', 'receptionist'])
                    ? AppointmentStatus::Confirmed->value
                    : AppointmentStatus::Pending->value,
                'reason' => $reason,
            ]);
        }, 3);
    }

    public function confirm(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            if ($locked->status !== AppointmentStatus::Pending->value) {
                throw ValidationException::withMessages([
                    'appointment' => 'يمكن تأكيد المواعيد المعلقة فقط.',
                ]);
            }

            if ($locked->starts_at->lte(now())) {
                throw ValidationException::withMessages([
                    'appointment' => 'لا يمكن تأكيد موعد بدأ بالفعل أو أصبح في الماضي.',
                ]);
            }

            $locked->update(['status' => AppointmentStatus::Confirmed->value]);

            return $locked->refresh();
        });
    }

    public function checkIn(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            if ($locked->status !== AppointmentStatus::Confirmed->value) {
                throw ValidationException::withMessages([
                    'appointment' => 'يجب تأكيد الموعد قبل تسجيل وصول المريض.',
                ]);
            }

            $locked->update([
                'status' => AppointmentStatus::Arrived->value,
                'arrived_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    public function complete(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            if ($locked->status !== AppointmentStatus::Arrived->value) {
                throw ValidationException::withMessages([
                    'appointment' => 'يجب تسجيل وصول المريض قبل إكمال الموعد.',
                ]);
            }

            if (! $locked->medicalRecord()->exists()) {
                throw ValidationException::withMessages([
                    'medical_record' => 'يجب حفظ التشخيص والعلاج في السجل الطبي قبل إكمال الموعد.',
                ]);
            }

            $locked->update([
                'status' => AppointmentStatus::Completed->value,
                'checked_out_at' => now(),
            ]);

            return $locked->refresh();
        });
    }

    public function cancel(Appointment $appointment, User $actor, ?string $reason = null): Appointment
    {
        return DB::transaction(function () use ($appointment, $actor, $reason) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            if (! in_array($locked->status, [
                AppointmentStatus::Pending->value,
                AppointmentStatus::Confirmed->value,
            ], true)) {
                throw ValidationException::withMessages([
                    'appointment' => 'لا يمكن إلغاء هذا الموعد بحالته الحالية.',
                ]);
            }

            $isReceptionOrAdmin = $actor->hasAnyRole(['admin', 'receptionist']);
            if (! $isReceptionOrAdmin && $locked->starts_at->lt(now()->addHours(6))) {
                throw ValidationException::withMessages([
                    'appointment' => 'يمكن للمريض إلغاء الموعد قبل بدايته بست ساعات على الأقل. بعد ذلك يجب التواصل مع موظف الاستقبال.',
                ]);
            }

            $locked->update([
                'status' => AppointmentStatus::Cancelled->value,
                'cancellation_reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }

    public function markAbsent(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);

            // A pending booking that was never confirmed must still count as an absence,
            // otherwise a patient could skip the two-absence restriction rule.
            $absentAllowed = in_array($locked->status, [
                AppointmentStatus::Pending->value,
                AppointmentStatus::Confirmed->value,
            ], true);

            if ($locked->starts_at->isFuture() || ! $absentAllowed) {
                throw ValidationException::withMessages([
                    'appointment' => 'لا يمكن تسجيل الغياب قبل بداية الموعد أو بعد تغيير حالته.',
                ]);
            }

            $locked->update(['status' => AppointmentStatus::Absent->value]);

            $patient = Patient::query()->lockForUpdate()->findOrFail($locked->patient_id);
            $missedAppointments = Appointment::query()
                ->where('patient_id', $patient->id)
                ->where('status', AppointmentStatus::Absent->value)
                ->whereBetween('starts_at', [now()->subDays(60), now()])
                ->count();

            if ($missedAppointments >= 2) {
                // The task specifies a two-week restriction after two absences in 60 days.
                $patient->update([
                    'is_booking_restricted' => true,
                    'restricted_until' => now()->addWeeks(2),
                ]);
            }

            return $locked->refresh();
        }, 3);
    }
}
