<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AppointmentBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }


    public function test_login_issues_a_jwt_that_can_access_protected_routes(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'email' => 'patient@example.test',
            'password' => 'ChangeMe-12345',
        ])->assertOk()
            ->assertJsonPath('data.token_type', 'bearer');

        $token = $response->json('data.access_token');
        $this->assertIsString($token);
        $this->assertSame(2, substr_count($token, '.'));

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'patient@example.test');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/logout')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me')
            ->assertUnauthorized();
    }


    public function test_form_requests_return_consistent_json_validation_errors(): void
    {
        $this->postJson('/api/v1/login', [])
            ->assertUnprocessable()
            ->assertJsonStructure([
                'success',
                'message',
                'errors' => ['email', 'password'],
            ]);
    }

    public function test_patient_can_book_an_available_doctor_slot(): void
    {
        $user = User::where('email', 'patient@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $date = Carbon::now()->next('Monday')->setTime(10, 0);

        $this->actingAs($user, 'api')->postJson('/api/v1/appointments', [
            'patient_id' => $user->patientProfile->id,
            'doctor_id' => $doctor->id,
            'starts_at' => $date->toDateTimeString(),
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
    }



    public function test_patient_with_an_active_absence_restriction_cannot_book(): void
    {
        $restrictedUser = User::where('email', 'patient3@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);

        $this->actingAs($restrictedUser, 'api')
            ->postJson('/api/v1/appointments', [
                'patient_id' => $restrictedUser->patientProfile->id,
                'doctor_id' => $doctor->id,
                'starts_at' => $startsAt->toDateTimeString(),
            ])
            ->assertUnprocessable();
    }

    public function test_patient_booking_moves_from_pending_to_confirmed_and_arrived(): void
    {
        $patientUser = User::where('email', 'patient@example.test')->firstOrFail();
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);

        $response = $this->actingAs($patientUser, 'api')->postJson('/api/v1/appointments', [
            'patient_id' => $patientUser->patientProfile->id,
            'doctor_id' => $doctor->id,
            'starts_at' => $startsAt->toDateTimeString(),
        ])->assertCreated()
            ->assertJsonPath('data.status', AppointmentStatus::Pending->value);

        $appointmentId = $response->json('data.id');

        $this->actingAs($receptionist, 'api')
            ->postJson("/api/v1/appointments/{$appointmentId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Confirmed->value);

        $this->postJson("/api/v1/appointments/{$appointmentId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Arrived->value);
    }

    public function test_two_patients_cannot_book_the_same_doctor_time(): void
    {
        $firstUser = User::where('email', 'patient@example.test')->firstOrFail();
        $secondUser = User::create([
            'name' => 'Second Patient',
            'email' => 'second-patient@example.test',
            'password' => Hash::make('ChangeMe-12345'),
            'is_active' => true,
        ]);
        $secondUser->assignRole('patient');
        $secondPatient = Patient::create(['user_id' => $secondUser->id]);
        $doctor = Doctor::firstOrFail();
        $date = Carbon::now()->next('Monday')->setTime(10, 0);
        $payload = ['doctor_id' => $doctor->id, 'starts_at' => $date->toDateTimeString()];

        $this->actingAs($firstUser, 'api')->postJson('/api/v1/appointments', $payload + [
            'patient_id' => $firstUser->patientProfile->id,
        ])->assertCreated();

        $this->actingAs($secondUser, 'api')->postJson('/api/v1/appointments', $payload + [
            'patient_id' => $secondPatient->id,
        ])->assertUnprocessable();
    }

    public function test_patient_cannot_book_overlapping_appointments_with_different_doctors(): void
    {
        $user = User::where('email', 'patient@example.test')->firstOrFail();
        $firstDoctor = Doctor::firstOrFail();
        $specialty = $firstDoctor->specialty;
        $secondDoctorUser = User::create([
            'name' => 'Second Doctor',
            'email' => 'second-doctor@example.test',
            'password' => Hash::make('ChangeMe-12345'),
            'is_active' => true,
        ]);
        $secondDoctorUser->assignRole('doctor');
        $secondDoctor = Doctor::create([
            'user_id' => $secondDoctorUser->id,
            'specialty_id' => $specialty->id,
            'consultation_minutes' => 30,
            'is_active' => true,
        ]);
        $secondDoctor->specialties()->sync([$specialty->id]);

        foreach (range(0, 5) as $day) {
            $secondDoctor->schedules()->create([
                'day_of_week' => $day,
                'starts_at' => '10:00:00',
                'ends_at' => '16:00:00',
                'slot_minutes' => 30,
                'is_active' => true,
            ]);
        }

        $date = Carbon::now()->next('Monday')->setTime(10, 0);
        $patientId = $user->patientProfile->id;

        $this->actingAs($user, 'api')->postJson('/api/v1/appointments', [
            'patient_id' => $patientId,
            'doctor_id' => $firstDoctor->id,
            'starts_at' => $date->toDateTimeString(),
        ])->assertCreated();

        $this->postJson('/api/v1/appointments', [
            'patient_id' => $patientId,
            'doctor_id' => $secondDoctor->id,
            'starts_at' => $date->toDateTimeString(),
        ])->assertUnprocessable();
    }

    public function test_admin_can_list_appointments(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        $this->actingAs($admin, 'api')
            ->getJson('/api/v1/appointments')
            ->assertOk();
    }

    public function test_patient_cannot_read_another_patients_appointment(): void
    {
        $patientUser = User::where('email', 'patient@example.test')->firstOrFail();
        $otherPatientUser = User::create([
            'name' => 'Other Patient',
            'email' => 'other-patient@example.test',
            'password' => Hash::make('ChangeMe-12345'),
            'is_active' => true,
        ]);
        $otherPatientUser->assignRole('patient');
        $otherPatient = Patient::create(['user_id' => $otherPatientUser->id]);
        $doctor = Doctor::firstOrFail();
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);

        $appointment = Appointment::create([
            'patient_id' => $otherPatient->id,
            'doctor_id' => $doctor->id,
            'specialty_id' => $doctor->specialty_id,
            'created_by' => $admin->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(30),
            'status' => AppointmentStatus::Confirmed->value,
        ]);

        $this->actingAs($patientUser, 'api')
            ->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertForbidden();
    }

    public function test_patient_cannot_cancel_inside_six_hours_but_reception_can(): void
    {
        $patientUser = User::where('email', 'patient@example.test')->firstOrFail();
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);

        $response = $this->actingAs($patientUser, 'api')->postJson('/api/v1/appointments', [
            'patient_id' => $patientUser->patientProfile->id,
            'doctor_id' => $doctor->id,
            'starts_at' => $startsAt->toDateTimeString(),
        ])->assertCreated();

        $appointmentId = $response->json('data.id');
        Carbon::setTestNow($startsAt->copy()->subHours(5));

        $this->actingAs($patientUser, 'api')
            ->postJson("/api/v1/appointments/{$appointmentId}/cancel")
            ->assertUnprocessable();

        $this->actingAs($receptionist, 'api')
            ->postJson("/api/v1/appointments/{$appointmentId}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Cancelled->value);

        Carbon::setTestNow();
    }

    public function test_a_pending_appointment_can_be_marked_absent_after_its_start_time(): void
    {
        $patient = Patient::firstOrFail();
        $doctor = Doctor::firstOrFail();
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $startsAt = now()->subHour();

        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'specialty_id' => $doctor->specialty_id,
            'created_by' => $admin->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(30),
            'status' => AppointmentStatus::Pending->value,
        ]);

        $result = app(\App\Services\AppointmentService::class)->markAbsent($appointment);

        $this->assertSame(AppointmentStatus::Absent->value, $result->status);
    }

    public function test_two_absences_within_sixty_days_restrict_booking_for_two_weeks(): void
    {
        $patient = Patient::firstOrFail();
        $doctor = Doctor::firstOrFail();
        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        foreach ([now()->subDays(2), now()->subDay()] as $startsAt) {
            $appointment = Appointment::create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'specialty_id' => $doctor->specialty_id,
                'created_by' => $admin->id,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addMinutes(30),
                'status' => AppointmentStatus::Confirmed->value,
            ]);

            app(\App\Services\AppointmentService::class)->markAbsent($appointment);
        }

        $patient->refresh();
        $this->assertTrue($patient->is_booking_restricted);
        $expectedStart = now()->addWeeks(2)->subSeconds(2);
        $expectedEnd = now()->addWeeks(2)->addSeconds(2);
        $this->assertTrue($patient->restricted_until->between($expectedStart, $expectedEnd));
    }



    public function test_patient_availability_hides_slots_that_conflict_with_their_other_doctor_appointments(): void
    {
        $patientUser = User::where('email', 'patient@example.test')->firstOrFail();
        $firstDoctor = Doctor::firstOrFail();
        $specialty = $firstDoctor->specialty;
        $secondDoctorUser = User::create([
            'name' => 'Availability Doctor',
            'email' => 'availability-doctor@example.test',
            'password' => Hash::make('ChangeMe-12345'),
            'is_active' => true,
        ]);
        $secondDoctorUser->assignRole('doctor');
        $secondDoctor = Doctor::create([
            'user_id' => $secondDoctorUser->id,
            'specialty_id' => $specialty->id,
            'consultation_minutes' => 30,
            'is_active' => true,
        ]);
        $secondDoctor->specialties()->sync([$specialty->id]);

        foreach (range(0, 5) as $day) {
            $secondDoctor->schedules()->create([
                'day_of_week' => $day,
                'starts_at' => '10:00:00',
                'ends_at' => '16:00:00',
                'slot_minutes' => 30,
                'is_active' => true,
            ]);
        }

        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);
        Appointment::create([
            'patient_id' => $patientUser->patientProfile->id,
            'doctor_id' => $firstDoctor->id,
            'specialty_id' => $specialty->id,
            'created_by' => User::where('email', 'admin@example.test')->firstOrFail()->id,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMinutes(30),
            'status' => AppointmentStatus::Confirmed->value,
        ]);

        $this->actingAs($patientUser, 'api')
            ->getJson("/api/v1/doctors/{$secondDoctor->id}/availability?date=".$startsAt->toDateString())
            ->assertOk()
            ->assertJsonMissing(['starts_at' => $startsAt->toDateTimeString()]);
    }

    public function test_receptionist_cannot_read_a_medical_record(): void
    {
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $patient = Patient::firstOrFail();
        $doctor = Doctor::firstOrFail();
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'specialty_id' => $doctor->specialty_id,
            'created_by' => User::where('email', 'admin@example.test')->firstOrFail()->id,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addMinutes(90),
            'status' => AppointmentStatus::Completed->value,
        ]);

        $this->actingAs($receptionist, 'api')
            ->getJson("/api/v1/appointments/{$appointment->id}/medical-record")
            ->assertForbidden();
    }


    public function test_admin_can_change_permissions_on_an_existing_core_role(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $receptionistRole = \Spatie\Permission\Models\Role::where('name', 'receptionist')->firstOrFail();

        $this->actingAs($admin, 'api')
            ->putJson("/api/v1/management/roles/{$receptionistRole->id}", [
                'permissions' => ['patients.view', 'patients.create', 'patients.manage', 'schedules.manage'],
            ])
            ->assertOk()
            ->assertJsonFragment(['name' => 'schedules.manage']);

        $this->assertTrue($receptionistRole->fresh()->hasPermissionTo('schedules.manage'));
    }

    public function test_admin_can_assign_a_role_to_a_user(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $user = User::create([
            'name' => 'New Patient',
            'email' => 'new-patient@example.test',
            'password' => Hash::make('ChangeMe-12345'),
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/management/users/{$user->id}/roles", ['role' => 'patient'])
            ->assertOk()
            ->assertJsonPath('data.roles.0.name', 'patient');

        $this->assertDatabaseHas('patients', ['user_id' => $user->id]);
    }

    public function test_admin_cannot_create_overlapping_working_periods_for_a_doctor(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/doctors/{$doctor->id}/schedules", [
                'day_of_week' => 1,
                'starts_at' => '11:00',
                'ends_at' => '12:00',
                'slot_minutes' => 30,
                'is_active' => true,
            ])
            ->assertUnprocessable();
    }

    public function test_doctor_cannot_complete_an_appointment_before_saving_a_medical_record(): void
    {
        $doctor = Doctor::firstOrFail();
        $patient = Patient::firstOrFail();
        $doctorUser = $doctor->user;
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'specialty_id' => $doctor->specialty_id,
            'created_by' => User::where('email', 'admin@example.test')->firstOrFail()->id,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addMinutes(90),
            'status' => AppointmentStatus::Arrived->value,
        ]);

        $this->actingAs($doctorUser, 'api')
            ->postJson("/api/v1/appointments/{$appointment->id}/complete")
            ->assertUnprocessable();
    }

    public function test_receptionist_can_book_for_a_restricted_patient_and_the_restriction_remains_active(): void
    {
        $restrictedUser = User::where('email', 'patient3@example.test')->firstOrFail();
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);

        $this->actingAs($receptionist, 'api')
            ->postJson('/api/v1/appointments', [
                'patient_id' => $restrictedUser->patientProfile->id,
                'doctor_id' => $doctor->id,
                'starts_at' => $startsAt->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', AppointmentStatus::Confirmed->value);

        $this->assertTrue($restrictedUser->patientProfile->fresh()->is_booking_restricted);
    }

    public function test_receptionist_can_view_available_slots_for_a_restricted_patient(): void
    {
        $restrictedUser = User::where('email', 'patient3@example.test')->firstOrFail();
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $date = Carbon::now()->next('Monday')->toDateString();

        $this->actingAs($receptionist, 'api')
            ->getJson("/api/v1/doctors/{$doctor->id}/availability?date={$date}&patient_id={$restrictedUser->patientProfile->id}")
            ->assertOk()
            ->assertJsonCount(12, 'data');
    }

    public function test_restricted_patient_cannot_see_self_service_availability_slots(): void
    {
        $restrictedUser = User::where('email', 'patient3@example.test')->firstOrFail();
        $doctor = Doctor::firstOrFail();
        $date = Carbon::now()->next('Monday')->toDateString();

        $this->actingAs($restrictedUser, 'api')
            ->getJson("/api/v1/doctors/{$doctor->id}/availability?date={$date}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_can_clear_a_patient_booking_restriction(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $patient = Patient::whereHas('user', fn ($query) => $query->where('email', 'patient3@example.test'))->firstOrFail();

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/management/patients/{$patient->id}/booking-restriction/clear")
            ->assertOk()
            ->assertJsonPath('data.is_booking_restricted', false)
            ->assertJsonPath('data.restricted_until', null);

        $this->assertFalse($patient->fresh()->is_booking_restricted);

        $doctor = Doctor::firstOrFail();
        $startsAt = Carbon::now()->next('Monday')->setTime(10, 0);
        $this->actingAs($patient->user, 'api')
            ->postJson('/api/v1/appointments', [
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'starts_at' => $startsAt->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', AppointmentStatus::Pending->value);
    }

    public function test_receptionist_cannot_clear_a_patient_booking_restriction(): void
    {
        $receptionist = User::where('email', 'reception@example.test')->firstOrFail();
        $patient = Patient::whereHas('user', fn ($query) => $query->where('email', 'patient3@example.test'))->firstOrFail();

        $this->actingAs($receptionist, 'api')
            ->postJson("/api/v1/management/patients/{$patient->id}/booking-restriction/clear")
            ->assertForbidden();
    }

    public function test_admin_cannot_delete_or_rename_a_core_permission(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();
        $permission = \Spatie\Permission\Models\Permission::where('name', 'roles.manage')->firstOrFail();

        $this->actingAs($admin, 'api')
            ->putJson("/api/v1/management/permissions/{$permission->id}", ['name' => 'access.manage'])
            ->assertUnprocessable();

        $this->actingAs($admin, 'api')
            ->deleteJson("/api/v1/management/permissions/{$permission->id}")
            ->assertUnprocessable();

        $this->assertDatabaseHas('permissions', ['id' => $permission->id, 'name' => 'roles.manage']);
    }

    public function test_admin_cannot_demote_the_last_active_administrator(): void
    {
        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        $this->actingAs($admin, 'api')
            ->postJson("/api/v1/management/users/{$admin->id}/roles", ['role' => 'patient'])
            ->assertUnprocessable();

        $this->assertTrue($admin->fresh()->hasRole('admin'));
    }

}
