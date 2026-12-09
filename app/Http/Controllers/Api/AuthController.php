<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\RegisterPatientRequest;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function register(RegisterPatientRequest $request)
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data) {
            $user = User::create($data);
            $user->assignRole('patient');
            Patient::create(['user_id' => $user->id]);

            return $user;
        });

        return response()->json([
            'data' => ['user' => $user, 'patient' => $user->patientProfile],
            'message' => 'تم إنشاء الحساب.',
        ], 201);
    }

    public function login(LoginRequest $request)
    {
        $credentials = $request->validated();

        $user = User::query()->where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password) || ! $user->is_active) {
            return response()->json([
                'message' => 'بيانات الدخول غير صحيحة أو الحساب غير نشط.',
            ], 401);
        }

        $token = auth('api')->login($user);

        return $this->respondWithToken($token, $user);
    }

    public function me(Request $request)
    {
        return response()->json([
            'data' => $request->user()->load('roles', 'permissions'),
        ]);
    }

    public function logout()
    {
        auth('api')->logout();

        return response()->json(['message' => 'تم تسجيل الخروج وإبطال الرمز.']);
    }

    public function refresh()
    {
        $user = auth('api')->user();
        $token = auth('api')->refresh();

        return $this->respondWithToken($token, $user);
    }

    private function respondWithToken(string $token, User $user)
    {
        return response()->json([
            'data' => [
                'access_token' => $token,
                'token_type' => 'bearer',
                'expires_in' => auth('api')->factory()->getTTL() * 60,
                'user' => $user->load('roles', 'permissions'),
            ],
        ]);
    }
}
