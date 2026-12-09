<?php

use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\DoctorScheduleController;
use App\Http\Controllers\Api\ManagementController;
use App\Http\Controllers\Api\MedicalRecordController;
use App\Http\Controllers\Api\PatientController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public registration and clinic directory.
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
    Route::get('/specialties', [DoctorController::class, 'specialties']);
    Route::get('/doctors', [DoctorController::class, 'index']);
    Route::get('/doctors/{doctor}', [DoctorController::class, 'show']);
    Route::get('/doctors/{doctor}/availability', [DoctorController::class, 'availability']);
    Route::get('/doctors/{doctor}/schedules', [DoctorScheduleController::class, 'index']);

    Route::middleware(['auth:api', 'active'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/refresh', [AuthController::class, 'refresh']);

        // Patient records are available only to authorized clinic staff.
        Route::middleware('permission:patients.view')->group(function () {
            Route::get('/patients', [PatientController::class, 'index']);
        });
        Route::post('/patients', [PatientController::class, 'store'])->middleware('permission:patients.create');
        Route::put('/patients/{patient}', [PatientController::class, 'update'])->middleware('permission:patients.manage');

        Route::middleware('permission:doctors.manage')->prefix('management')->group(function () {
            Route::get('/doctors', [ManagementController::class, 'doctors']);
            Route::post('/doctors', [ManagementController::class, 'storeDoctor']);
            Route::put('/doctors/{doctor}', [ManagementController::class, 'updateDoctor']);
            Route::delete('/doctors/{doctor}', [ManagementController::class, 'deleteDoctor']);

            Route::get('/specialties', [ManagementController::class, 'specialties']);
            Route::post('/specialties', [ManagementController::class, 'storeSpecialty']);
            Route::put('/specialties/{specialty}', [ManagementController::class, 'updateSpecialty']);
            Route::delete('/specialties/{specialty}', [ManagementController::class, 'deleteSpecialty']);
        });

        Route::middleware(['role:admin', 'permission:patients.restrictions.manage'])
            ->post('/management/patients/{patient}/booking-restriction/clear', [ManagementController::class, 'clearBookingRestriction']);

        Route::middleware(['permission:roles.manage', 'can:manage-clinic-access'])->prefix('management')->group(function () {
            Route::get('/users', [ManagementController::class, 'users']);
            Route::post('/users/{user}/roles', [ManagementController::class, 'assignUserRole']);
            Route::delete('/users/{user}/roles/{role}', [ManagementController::class, 'removeUserRole']);

            Route::get('/roles', [ManagementController::class, 'roles']);
            Route::get('/roles/{role}', [ManagementController::class, 'showRole']);
            Route::post('/roles', [ManagementController::class, 'storeRole']);
            Route::put('/roles/{role}', [ManagementController::class, 'updateRole']);
            Route::delete('/roles/{role}', [ManagementController::class, 'deleteRole']);

            Route::get('/permissions', [ManagementController::class, 'permissions']);
            Route::post('/permissions', [ManagementController::class, 'storePermission']);
            Route::put('/permissions/{permission}', [ManagementController::class, 'updatePermission']);
            Route::delete('/permissions/{permission}', [ManagementController::class, 'deletePermission']);
        });

        Route::middleware('permission:schedules.manage')->group(function () {
            Route::post('/doctors/{doctor}/schedules', [DoctorScheduleController::class, 'store']);
            Route::put('/doctors/{doctor}/schedules/{schedule}', [DoctorScheduleController::class, 'update']);
            Route::delete('/doctors/{doctor}/schedules/{schedule}', [DoctorScheduleController::class, 'destroy']);
        });

        Route::get('/appointments', [AppointmentController::class, 'index']);
        Route::post('/appointments', [AppointmentController::class, 'store'])->middleware('permission:appointments.create');
        Route::get('/appointments/{appointment}', [AppointmentController::class, 'show']);
        Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel']);
        Route::post('/appointments/{appointment}/confirm', [AppointmentController::class, 'confirm'])->middleware('permission:appointments.confirm');
        Route::post('/appointments/{appointment}/check-in', [AppointmentController::class, 'checkIn'])->middleware('permission:appointments.check-in');
        Route::post('/appointments/{appointment}/absent', [AppointmentController::class, 'markAbsent'])->middleware('permission:appointments.check-in');
        Route::post('/appointments/{appointment}/complete', [AppointmentController::class, 'complete']);

        Route::get('/appointments/{appointment}/medical-record', [MedicalRecordController::class, 'show']);
        Route::put('/appointments/{appointment}/medical-record', [MedicalRecordController::class, 'upsert']);
    });
});
