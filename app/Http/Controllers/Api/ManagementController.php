<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AssignUserRoleRequest;
use App\Http\Requests\Api\PermissionIndexRequest;
use App\Http\Requests\Api\RoleIndexRequest;
use App\Http\Requests\Api\StoreDoctorRequest;
use App\Http\Requests\Api\StorePermissionRequest;
use App\Http\Requests\Api\StoreRoleRequest;
use App\Http\Requests\Api\StoreSpecialtyRequest;
use App\Http\Requests\Api\UpdateDoctorRequest;
use App\Http\Requests\Api\UpdatePermissionRequest;
use App\Http\Requests\Api\UpdateRoleRequest;
use App\Http\Requests\Api\UpdateSpecialtyRequest;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ManagementController extends Controller
{
    private const CORE_ROLES = ['admin', 'doctor', 'patient', 'receptionist'];

    private const CORE_PERMISSIONS = [
        'appointments.create',
        'appointments.confirm',
        'appointments.check-in',
        'doctors.manage',
        'schedules.manage',
        'roles.manage',
        'patients.create',
        'patients.manage',
        'patients.view',
        'patients.restrictions.manage',
    ];

    public function specialties()
    {
        return response()->json([
            'data' => Specialty::query()->withCount('doctors')->orderBy('name')->paginate(20),
        ]);
    }

    public function storeSpecialty(StoreSpecialtyRequest $request)
    {
        $data = $request->validated();

        return response()->json(['data' => Specialty::create($data)], 201);
    }

    public function updateSpecialty(UpdateSpecialtyRequest $request, Specialty $specialty)
    {
        $data = $request->validated();

        DB::transaction(function () use ($specialty, $data) {
            $lockedSpecialty = Specialty::query()->lockForUpdate()->findOrFail($specialty->id);
            $lockedSpecialty->update($data);
        });

        return response()->json(['data' => $specialty->refresh()]);
    }

    public function deleteSpecialty(Specialty $specialty)
    {
        DB::transaction(function () use ($specialty) {
            $lockedSpecialty = Specialty::query()->lockForUpdate()->findOrFail($specialty->id);

            if ($lockedSpecialty->doctors()->exists()
                || Doctor::query()->where('specialty_id', $lockedSpecialty->id)->exists()
                || $lockedSpecialty->appointments()->exists()) {
                abort(409, 'لا يمكن حذف تخصص مرتبط بأطباء أو مواعيد.');
            }

            $lockedSpecialty->delete();
        });

        return response()->json(['message' => 'تم حذف التخصص.']);
    }

    public function doctors()
    {
        return response()->json([
            'data' => Doctor::query()
                ->with(['user:id,name,email,phone,is_active', 'specialty', 'specialties'])
                ->paginate(20),
        ]);
    }

    public function storeDoctor(StoreDoctorRequest $request)
    {
        $data = $request->validated();

        $doctor = DB::transaction(function () use ($data) {
            $specialties = Specialty::query()
                ->whereIn('id', $data['specialty_ids'])
                ->where('is_active', true)
                ->count();

            if ($specialties !== count($data['specialty_ids'])) {
                abort(422, 'يجب اختيار تخصصات نشطة فقط.');
            }

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => Hash::make($data['password']),
                'is_active' => $data['is_active'] ?? true,
            ]);
            $user->assignRole('doctor');

            $doctor = Doctor::create([
                'user_id' => $user->id,
                'specialty_id' => $data['specialty_ids'][0],
                'consultation_minutes' => $data['consultation_minutes'],
                'bio' => $data['bio'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);
            $doctor->specialties()->sync($data['specialty_ids']);

            return $doctor;
        });

        return response()->json([
            'data' => $doctor->load(['user:id,name,email,phone,is_active', 'specialty', 'specialties']),
        ], 201);
    }

    public function updateDoctor(UpdateDoctorRequest $request, Doctor $doctor)
    {
        $data = $request->validated();

        DB::transaction(function () use ($doctor, $data) {
            $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);

            if (isset($data['specialty_ids'])) {
                $activeCount = Specialty::query()
                    ->whereIn('id', $data['specialty_ids'])
                    ->where('is_active', true)
                    ->count();

                if ($activeCount !== count($data['specialty_ids'])) {
                    abort(422, 'يجب اختيار تخصصات نشطة فقط.');
                }

                $doctor->specialty_id = $data['specialty_ids'][0];
                $doctor->save();
                $doctor->specialties()->sync($data['specialty_ids']);
            }

            $doctor->user->update(array_intersect_key($data, array_flip(['name', 'email', 'phone'])));
            $doctor->update(array_intersect_key($data, array_flip(['consultation_minutes', 'bio', 'is_active'])));

            if (array_key_exists('consultation_minutes', $data)) {
                $doctor->schedules()->update(['slot_minutes' => $data['consultation_minutes']]);
            }

            if (array_key_exists('is_active', $data)) {
                $doctor->user->update(['is_active' => $data['is_active']]);
            }
        });

        return response()->json([
            'data' => $doctor->refresh()->load(['user:id,name,email,phone,is_active', 'specialty', 'specialties']),
        ]);
    }

    public function deleteDoctor(Doctor $doctor)
    {
        // Keep historical appointments and medical records; deactivate the account instead of deleting it.
        DB::transaction(function () use ($doctor) {
            $doctor = Doctor::query()->lockForUpdate()->findOrFail($doctor->id);
            $doctor->update(['is_active' => false]);
            $doctor->user()->update(['is_active' => false]);
            $doctor->schedules()->update(['is_active' => false]);
        });

        return response()->json(['message' => 'تم إيقاف الطبيب مع الاحتفاظ بسجلاته ومواعيده السابقة.']);
    }

    public function clearBookingRestriction(Patient $patient)
    {
        DB::transaction(function () use ($patient) {
            $lockedPatient = Patient::query()->lockForUpdate()->findOrFail($patient->id);
            $lockedPatient->update([
                'is_booking_restricted' => false,
                'restricted_until' => null,
            ]);
        });

        return response()->json([
            'message' => 'تم رفع قيد الحجز عن المريض.',
            'data' => $patient->refresh(),
        ]);
    }

    public function roles(RoleIndexRequest $request)
    {
        $filters = $request->validated();
        $query = Role::query()->with('permissions')->orderBy('name');

        if (isset($filters['search'])) {
            $query->where('name', 'like', '%'.$filters['search'].'%');
        }

        if (isset($filters['permission'])) {
            $query->whereHas('permissions', fn ($permissions) =>
                $permissions->where('name', $filters['permission'])
            );
        }

        return response()->json(['data' => $query->paginate(20)]);
    }

    public function showRole(Role $role)
    {
        return response()->json(['data' => $role->load('permissions')]);
    }

    public function permissions(PermissionIndexRequest $request)
    {
        $filters = $request->validated();
        $query = Permission::query()->orderBy('name');

        if (isset($filters['search'])) {
            $query->where('name', 'like', '%'.$filters['search'].'%');
        }

        return response()->json(['data' => $query->paginate(30)]);
    }

    public function storePermission(StorePermissionRequest $request)
    {
        $data = $request->validated();

        $permission = Permission::create([
            'name' => $data['name'],
            'guard_name' => 'web',
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['data' => $permission], 201);
    }

    public function updatePermission(UpdatePermissionRequest $request, Permission $permission)
    {
        abort_if(in_array($permission->name, self::CORE_PERMISSIONS, true), 422,
            'لا يمكن إعادة تسمية صلاحية أساسية يعتمد عليها النظام.');

        $data = $request->validated();

        $permission->update(['name' => $data['name']]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['data' => $permission->refresh()]);
    }

    public function deletePermission(Permission $permission)
    {
        abort_if(in_array($permission->name, self::CORE_PERMISSIONS, true), 422,
            'لا يمكن حذف صلاحية أساسية يعتمد عليها النظام.');

        $permission->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => 'تم حذف الصلاحية.']);
    }

    public function storeRole(StoreRoleRequest $request)
    {
        $data = $request->validated();

        $role = DB::transaction(function () use ($data) {
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
            $role->syncPermissions($data['permissions'] ?? []);

            return $role;
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['data' => $role->load('permissions')], 201);
    }

    public function updateRole(UpdateRoleRequest $request, Role $role)
    {
        $data = $request->validated();

        if (in_array($role->name, self::CORE_ROLES, true) && array_key_exists('name', $data)) {
            abort(422, 'لا يمكن إعادة تسمية الأدوار الأساسية، لكن يمكن تعديل صلاحياتها.');
        }

        if ($role->name === 'admin'
            && array_key_exists('permissions', $data)
            && ! in_array('roles.manage', $data['permissions'], true)) {
            abort(422, 'يجب أن يحتفظ دور المدير بصلاحية إدارة الأدوار والصلاحيات.');
        }

        if (array_key_exists('name', $data)) {
            $role->update(['name' => $data['name']]);
        }

        if (array_key_exists('permissions', $data)) {
            $role->syncPermissions($data['permissions']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['data' => $role->load('permissions')]);
    }

    public function deleteRole(Role $role)
    {
        abort_if(in_array($role->name, self::CORE_ROLES, true), 422, 'لا يمكن حذف الأدوار الأساسية.');
        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(['message' => 'تم حذف الدور.']);
    }

    public function users()
    {
        return response()->json([
            'data' => User::query()->with('roles:id,name')->orderBy('name')->paginate(20),
        ]);
    }

    public function assignUserRole(AssignUserRoleRequest $request, User $user)
    {
        $data = $request->validated();

        $role = Role::query()->where('name', $data['role'])->firstOrFail();

        if ($user->hasRole('admin') && $role->name !== 'admin') {
            if ($user->is($request->user())) {
                abort(422, 'لا يمكن إزالة صلاحية المدير من حسابك الحالي.');
            }

            $activeAdmins = User::query()->role('admin')->where('is_active', true)->count();
            if ($user->is_active && $activeAdmins <= 1) {
                abort(422, 'يجب الاحتفاظ بمدير نشط واحد على الأقل.');
            }
        }

        DB::transaction(function () use ($user, $role) {
            $this->ensureRoleProfileExists($user, $role->name);
            $user->syncRoles([$role]);
        });

        return response()->json(['data' => $user->refresh()->load('roles:id,name')]);
    }

    public function removeUserRole(Request $request, User $user, Role $role)
    {
        if ($user->is($request->user()) && $role->name === 'admin') {
            abort(422, 'لا يمكن إزالة صلاحية المدير من حسابك الحالي.');
        }

        if ($role->name === 'admin' && $user->hasRole('admin')) {
            $activeAdmins = User::query()->role('admin')->where('is_active', true)->count();
            if ($activeAdmins <= 1) {
                abort(422, 'يجب الاحتفاظ بمدير نشط واحد على الأقل.');
            }
        }

        $user->removeRole($role);

        return response()->json(['data' => $user->refresh()->load('roles:id,name')]);
    }

    private function ensureRoleProfileExists(User $user, string $role): void
    {
        if ($role === 'doctor' && ! $user->doctorProfile()->exists()) {
            abort(422, 'أنشئ ملف الطبيب أولاً قبل إسناد دور الطبيب.');
        }

        if ($role === 'patient' && ! $user->patientProfile()->exists()) {
            Patient::create(['user_id' => $user->id]);
        }
    }
}
