<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpsertMedicalRecordRequest;
use App\Models\Appointment;
use App\Models\MedicalRecord;
use Illuminate\Support\Facades\DB;

class MedicalRecordController extends Controller
{
    public function upsert(UpsertMedicalRecordRequest $request, Appointment $appointment)
    {
        $this->authorize('updateMedicalRecord', $appointment);

        if (! in_array($appointment->status, [AppointmentStatus::Arrived->value, AppointmentStatus::Completed->value], true)) {
            abort(422, 'يجب تسجيل وصول المريض قبل إضافة السجل الطبي أو تعديله.');
        }

        if ($appointment->status === AppointmentStatus::Completed->value && ! $appointment->medicalRecord()->exists()) {
            abort(422, 'لا يمكن إنشاء سجل طبي جديد لموعد مكتمل.');
        }

        $data = $request->validated();

        $doctor = $request->user()->doctorProfile;
        abort_unless($doctor, 403);

        $record = DB::transaction(function () use ($appointment, $doctor, $data) {
            $lockedAppointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            if (! in_array($lockedAppointment->status, [AppointmentStatus::Arrived->value, AppointmentStatus::Completed->value], true)) {
                abort(409, 'تغيرت حالة الموعد. أعد تحميل البيانات قبل تعديل السجل.');
            }

            if ($lockedAppointment->status === AppointmentStatus::Completed->value && ! $lockedAppointment->medicalRecord()->exists()) {
                abort(409, 'لا يمكن إنشاء سجل طبي جديد لموعد مكتمل.');
            }

            return MedicalRecord::updateOrCreate(
                ['appointment_id' => $lockedAppointment->id],
                ['doctor_id' => $doctor->id, ...$data],
            );
        });

        return response()->json(['data' => $record]);
    }

    public function show(Appointment $appointment)
    {
        $this->authorize('viewMedicalRecord', $appointment);

        return response()->json(['data' => $appointment->medicalRecord]);
    }
}
