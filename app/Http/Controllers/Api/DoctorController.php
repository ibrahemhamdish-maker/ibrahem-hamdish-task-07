<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DoctorAvailabilityRequest;
use App\Http\Requests\Api\DoctorDirectoryRequest;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialty;
use Illuminate\Support\Carbon;

class DoctorController extends Controller
{
    public function index(DoctorDirectoryRequest $request)
    {
        $filters = $request->validated();
        $query = Doctor::query()
            ->with(['user:id,name', 'specialty', 'specialties'])
            ->where('is_active', true)
            ->whereHas('user', fn ($user) => $user->where('is_active', true));

        if (isset($filters['specialty_id'])) {
            $specialtyId = (int) $filters['specialty_id'];
            $query->whereHas('specialties', fn ($specialties) => $specialties
                ->where('specialties.id', $specialtyId)
                ->where('specialties.is_active', true));
        }

        return response()->json(['data' => $query->paginate(20)]);
    }

    public function show(Doctor $doctor)
    {
        abort_unless($doctor->is_active && $doctor->user?->is_active, 404);

        return response()->json([
            'data' => $doctor->load([
                'user:id,name',
                'specialty',
                'specialties',
                'schedules' => fn ($schedules) => $schedules->where('is_active', true),
            ]),
        ]);
    }

    public function availability(DoctorAvailabilityRequest $request, Doctor $doctor)
    {
        $data = $request->validated();

        abort_unless($doctor->is_active && $doctor->user?->is_active, 404);

        $date = Carbon::parse($data['date']);
        $schedules = $doctor->schedules()
            ->where('day_of_week', $date->dayOfWeek)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('effective_from')
                ->orWhereDate('effective_from', '<=', $date->toDateString()))
            ->where(fn ($query) => $query->whereNull('effective_until')
                ->orWhereDate('effective_until', '>=', $date->toDateString()))
            ->orderBy('starts_at')
            ->get();

        $busyAppointments = Appointment::query()
            ->where('doctor_id', $doctor->id)
            ->whereIn('status', [
                AppointmentStatus::Pending->value,
                AppointmentStatus::Confirmed->value,
                AppointmentStatus::Arrived->value,
            ])
            ->whereDate('starts_at', $date->toDateString())
            ->get(['starts_at', 'ends_at']);

        // Hide slots that conflict with the selected patient's other appointments.
        $authenticatedUser = auth('api')->user();
        $patient = null;

        if ($authenticatedUser?->hasRole('patient')) {
            $patient = $authenticatedUser->patientProfile;

            if (isset($data['patient_id']) && (int) $data['patient_id'] !== (int) $patient?->id) {
                abort(403, 'يمكن للمريض عرض الأوقات المتاحة لملفه فقط.');
            }
        } elseif ($authenticatedUser?->hasAnyRole(['admin', 'receptionist']) && isset($data['patient_id'])) {
            $patient = Patient::query()->findOrFail($data['patient_id']);
        } elseif (isset($data['patient_id'])) {
            abort(403, 'يجب تسجيل الدخول بصلاحية موظف الاستقبال أو المدير لاختيار مريض آخر.');
        }

        $isPatientSelfService = $authenticatedUser?->hasRole('patient') ?? false;
        $restrictionIsActive = $patient?->is_booking_restricted
            && ($patient->restricted_until === null || $patient->restricted_until->isFuture());

        // Staff need to see available times to make an authorized booking for a
        // restricted patient. Only the patient's self-service view is blocked.
        if ($isPatientSelfService && $restrictionIsActive) {
            return response()->json([
                'data' => [],
                'message' => 'الحساب مقيّد مؤقتاً من الحجز الذاتي. يمكن لموظف الاستقبال أو المدير الحجز للمريض.',
            ]);
        }

        $patientAppointments = $patient
            ? Appointment::query()
                ->where('patient_id', $patient->id)
                ->whereIn('status', [
                AppointmentStatus::Pending->value,
                AppointmentStatus::Confirmed->value,
                AppointmentStatus::Arrived->value,
            ])
                ->whereDate('starts_at', $date->toDateString())
                ->get(['starts_at', 'ends_at'])
            : collect();

        $slots = [];
        foreach ($schedules as $schedule) {
            $cursor = $date->copy()->setTimeFromTimeString($schedule->starts_at);
            $closingTime = $date->copy()->setTimeFromTimeString($schedule->ends_at);

            while ($cursor->copy()->addMinutes($doctor->consultation_minutes)->lte($closingTime)) {
                $endsAt = $cursor->copy()->addMinutes($doctor->consultation_minutes);
                $doctorIsBusy = $busyAppointments->contains(fn ($appointment) =>
                    $appointment->starts_at->lt($endsAt) && $appointment->ends_at->gt($cursor)
                );
                $patientIsBusy = $patientAppointments->contains(fn ($appointment) =>
                    $appointment->starts_at->lt($endsAt) && $appointment->ends_at->gt($cursor)
                );

                if (! $doctorIsBusy && ! $patientIsBusy && $cursor->isFuture()) {
                    $slots[] = [
                        'starts_at' => $cursor->toDateTimeString(),
                        'ends_at' => $endsAt->toDateTimeString(),
                    ];
                }

                $cursor->addMinutes($schedule->slot_minutes);
            }
        }

        return response()->json(['data' => $slots]);
    }

    public function specialties()
    {
        return response()->json([
            'data' => Specialty::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }
}
