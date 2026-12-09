<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StorePatientRequest;
use App\Http\Requests\Api\UpdatePatientRequest;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PatientController extends Controller
{
    public function index()
    {
        return response()->json([
            'data' => Patient::query()->with('user:id,name,email,phone')->paginate(20),
        ]);
    }

    public function store(StorePatientRequest $request)
    {
        $data = $request->validated();

        $patient = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
                'is_active' => true,
            ]);
            $user->assignRole('patient');

            return Patient::create([
                'user_id' => $user->id,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'address' => $data['address'] ?? null,
            ]);
        });

        return response()->json([
            'data' => $patient->load('user:id,name,email,phone'),
            'message' => 'تم تسجيل المريض. يجب تسليم كلمة المرور الأولية للمريض بطريقة آمنة.',
        ], 201);
    }

    public function update(UpdatePatientRequest $request, Patient $patient)
    {
        $data = $request->validated();

        DB::transaction(function () use ($patient, $data) {
            $patient->user->update(array_intersect_key($data, array_flip(['name', 'email', 'phone'])));
            $patient->update(array_intersect_key($data, array_flip(['date_of_birth', 'gender', 'address'])));
        });

        return response()->json([
            'data' => $patient->refresh()->load('user:id,name,email,phone'),
        ]);
    }
}
