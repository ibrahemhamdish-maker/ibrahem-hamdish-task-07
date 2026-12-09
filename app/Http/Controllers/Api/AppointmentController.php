<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AppointmentIndexRequest;
use App\Http\Requests\Api\CancelAppointmentRequest;
use App\Http\Requests\Api\StoreAppointmentRequest;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AppointmentService;
use Illuminate\Support\Carbon;

class AppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $service)
    {
    }

    public function index(AppointmentIndexRequest $request)
    {
        $query = Appointment::query()->with([
            'patient.user',
            'doctor.user',
            'specialty',
        ]);

        if ($request->user()->hasRole('doctor')) {
            $query->whereHas('doctor', fn ($doctor) => $doctor->where('user_id', $request->user()->id));
        } elseif ($request->user()->hasRole('patient')) {
            $query->whereHas('patient', fn ($patient) => $patient->where('user_id', $request->user()->id));
        } elseif (! $request->user()->hasAnyRole(['admin', 'receptionist'])) {
            $query->whereRaw('1 = 0');
        }

        $filters = $request->validated();

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['from'])) {
            $query->whereDate('starts_at', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->whereDate('starts_at', '<=', $filters['to']);
        }

        return response()->json([
            'data' => $query->orderBy('starts_at')->paginate(20),
        ]);
    }

    public function store(StoreAppointmentRequest $request)
    {
        $data = $request->validated();

        $patient = Patient::query()->findOrFail($data['patient_id']);
        if ($request->user()->hasRole('patient') && (int) $patient->user_id !== (int) $request->user()->id) {
            abort(403, 'يمكن للمريض الحجز لملفه الشخصي فقط.');
        }

        $appointment = $this->service->book(
            $patient,
            Doctor::query()->findOrFail($data['doctor_id']),
            Carbon::parse($data['starts_at']),
            $request->user(),
            $data['reason'] ?? null,
            $data['specialty_id'] ?? null,
        );

        return response()->json([
            'data' => $appointment->load(['patient.user', 'doctor.user', 'specialty']),
            'message' => 'تم حجز الموعد.',
        ], 201);
    }

    public function show(Appointment $appointment)
    {
        $this->authorize('view', $appointment);

        return response()->json([
            'data' => $appointment->load(['patient.user', 'doctor.user', 'specialty']),
        ]);
    }

    public function cancel(CancelAppointmentRequest $request, Appointment $appointment)
    {
        $this->authorize('cancel', $appointment);
        $data = $request->validated();

        return response()->json([
            'data' => $this->service->cancel($appointment, $request->user(), $data['reason'] ?? null),
        ]);
    }

    public function confirm(Appointment $appointment)
    {
        $this->authorize('confirm', $appointment);

        return response()->json(['data' => $this->service->confirm($appointment)]);
    }

    public function checkIn(Appointment $appointment)
    {
        $this->authorize('checkIn', $appointment);

        return response()->json(['data' => $this->service->checkIn($appointment)]);
    }

    public function markAbsent(Appointment $appointment)
    {
        $this->authorize('checkIn', $appointment);

        return response()->json(['data' => $this->service->markAbsent($appointment)]);
    }

    public function complete(Appointment $appointment)
    {
        $this->authorize('updateMedicalRecord', $appointment);

        return response()->json(['data' => $this->service->complete($appointment)]);
    }
}
