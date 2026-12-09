<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreDoctorScheduleRequest;
use App\Http\Requests\Api\UpdateDoctorScheduleRequest;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use Illuminate\Support\Facades\DB;

class DoctorScheduleController extends Controller
{
    public function index(Doctor $doctor)
    {
        abort_unless($doctor->is_active && $doctor->user?->is_active, 404);

        return response()->json([
            'data' => $doctor->schedules()
                ->where('is_active', true)
                ->orderBy('day_of_week')
                ->orderBy('starts_at')
                ->get(),
        ]);
    }

    public function store(StoreDoctorScheduleRequest $request, Doctor $doctor)
    {
        $data = $request->validated();

        $schedule = DB::transaction(function () use ($doctor, $data) {
            $lockedDoctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $this->validateScheduleDuration($lockedDoctor, $data);
            $this->ensureValidDateRange($data);
            $this->ensureNoOverlap($lockedDoctor, $data);

            return $lockedDoctor->schedules()->create($data);
        });

        return response()->json(['data' => $schedule], 201);
    }

    public function update(UpdateDoctorScheduleRequest $request, Doctor $doctor, DoctorSchedule $schedule)
    {
        abort_unless((int) $schedule->doctor_id === (int) $doctor->id, 404);

        $data = $request->validated();

        $updatedSchedule = DB::transaction(function () use ($doctor, $schedule, $data) {
            $lockedDoctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $lockedSchedule = DoctorSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless((int) $lockedSchedule->doctor_id === (int) $lockedDoctor->id, 404);

            $merged = array_merge($lockedSchedule->getAttributes(), $data);
            $this->validateScheduleDuration($lockedDoctor, $merged);
            $this->ensureValidDateRange($merged);
            $this->ensureNoOverlap($lockedDoctor, $merged, $lockedSchedule->id);
            $lockedSchedule->update($data);

            return $lockedSchedule->refresh();
        });

        return response()->json(['data' => $updatedSchedule]);
    }

    public function destroy(Doctor $doctor, DoctorSchedule $schedule)
    {
        DB::transaction(function () use ($doctor, $schedule) {
            Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $lockedSchedule = DoctorSchedule::query()->lockForUpdate()->findOrFail($schedule->id);
            abort_unless((int) $lockedSchedule->doctor_id === (int) $doctor->id, 404);
            $lockedSchedule->delete();
        });

        return response()->json(['message' => 'تم حذف فترة الدوام.']);
    }

    private function validateScheduleDuration(Doctor $doctor, array $data): void
    {
        if ((int) ($data['slot_minutes'] ?? 0) !== (int) $doctor->consultation_minutes) {
            abort(422, 'يجب أن تساوي مدة الفترة مدة الكشف المحددة للطبيب.');
        }
    }

    private function ensureValidDateRange(array $data): void
    {
        if (! empty($data['effective_from']) && ! empty($data['effective_until'])
            && $data['effective_until'] < $data['effective_from']) {
            abort(422, 'تاريخ نهاية فترة الدوام يجب ألا يسبق تاريخ بدايتها.');
        }
    }

    private function ensureNoOverlap(Doctor $doctor, array $data, ?int $ignoreId = null): void
    {
        if (($data['ends_at'] ?? '') <= ($data['starts_at'] ?? '')) {
            abort(422, 'وقت نهاية الدوام يجب أن يكون بعد وقت البداية.');
        }

        if (! ($data['is_active'] ?? true)) {
            return;
        }

        $query = $doctor->schedules()
            ->where('is_active', true)
            ->where('day_of_week', $data['day_of_week'])
            ->where('starts_at', '<', $data['ends_at'])
            ->where('ends_at', '>', $data['starts_at']);

        if (! empty($data['effective_until'])) {
            $query->where(fn ($dateQuery) => $dateQuery
                ->whereNull('effective_from')
                ->orWhereDate('effective_from', '<=', $data['effective_until']));
        }

        if (! empty($data['effective_from'])) {
            $query->where(fn ($dateQuery) => $dateQuery
                ->whereNull('effective_until')
                ->orWhereDate('effective_until', '>=', $data['effective_from']));
        }

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->exists()) {
            abort(422, 'فترة الدوام تتداخل مع فترة أخرى للطبيب في اليوم نفسه.');
        }
    }
}
