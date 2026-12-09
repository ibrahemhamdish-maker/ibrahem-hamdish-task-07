<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);

        $admin = $this->createUser('admin@example.test', 'Clinic Admin');
        $admin->syncRoles(['admin']);

        $receptionist = $this->createUser('reception@example.test', 'Reception User');
        $receptionist->syncRoles(['receptionist']);

        $generalDentistry = Specialty::firstOrCreate(
            ['name' => 'General Dentistry'],
            ['description' => 'General dental examinations and routine care.', 'is_active' => true],
        );
        $orthodontics = Specialty::firstOrCreate(
            ['name' => 'Orthodontics'],
            ['description' => 'Diagnosis and treatment planning for dental alignment.', 'is_active' => true],
        );
        $endodontics = Specialty::firstOrCreate(
            ['name' => 'Endodontics'],
            ['description' => 'Dental pulp and root canal care.', 'is_active' => true],
        );

        $firstDoctor = $this->createDoctor(
            email: 'doctor@example.test',
            name: 'Dr Demo',
            primarySpecialty: $generalDentistry,
            specialties: [$generalDentistry, $orthodontics],
            consultationMinutes: 30,
            workingDays: [0, 1, 2, 3, 4],
            opensAt: '10:00:00',
            closesAt: '16:00:00',
        );

        $this->createDoctor(
            email: 'doctor2@example.test',
            name: 'Dr Second',
            primarySpecialty: $endodontics,
            specialties: [$endodontics, $generalDentistry],
            consultationMinutes: 45,
            workingDays: [1, 3, 5],
            opensAt: '09:00:00',
            closesAt: '15:00:00',
        );

        $this->createPatient('patient@example.test', 'Demo Patient');
        $secondPatient = $this->createPatient('patient2@example.test', 'Second Patient');
        $restrictedPatient = $this->createPatient('patient3@example.test', 'Restricted Patient');

        $restrictedPatient->update([
            'is_booking_restricted' => true,
            'restricted_until' => now()->addWeeks(2),
        ]);

        // Seed two historical absences to demonstrate the rolling 60-day restriction rule.
        foreach ([today()->subDays(5)->setTime(11, 0), today()->subDays(2)->setTime(11, 0)] as $missedAt) {
            Appointment::firstOrCreate(
                [
                    'patient_id' => $restrictedPatient->id,
                    'doctor_id' => $firstDoctor->id,
                    'starts_at' => $missedAt,
                ],
                [
                    'specialty_id' => $generalDentistry->id,
                    'created_by' => $admin->id,
                    'ends_at' => $missedAt->copy()->addMinutes(30),
                    'status' => AppointmentStatus::Absent->value,
                ],
            );
        }
    }

    private function createUser(string $email, string $name): User
    {
        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make('ChangeMe-12345'),
                'is_active' => true,
            ],
        );

        $user->update([
            'name' => $name,
            'is_active' => true,
        ]);

        return $user;
    }

    private function createPatient(string $email, string $name): Patient
    {
        $user = $this->createUser($email, $name);
        $user->update(['name' => $name, 'is_active' => true]);
        $user->syncRoles(['patient']);

        return Patient::firstOrCreate(['user_id' => $user->id]);
    }

    /**
     * @param  array<int, Specialty>  $specialties
     * @param  array<int, int>  $workingDays
     */
    private function createDoctor(
        string $email,
        string $name,
        Specialty $primarySpecialty,
        array $specialties,
        int $consultationMinutes,
        array $workingDays,
        string $opensAt,
        string $closesAt,
    ): Doctor {
        $user = $this->createUser($email, $name);
        $user->update(['name' => $name, 'is_active' => true]);
        $user->syncRoles(['doctor']);

        $doctor = Doctor::firstOrCreate(
            ['user_id' => $user->id],
            [
                'specialty_id' => $primarySpecialty->id,
                'consultation_minutes' => $consultationMinutes,
                'bio' => 'Demonstration doctor profile.',
                'is_active' => true,
            ],
        );

        $doctor->update([
            'specialty_id' => $primarySpecialty->id,
            'consultation_minutes' => $consultationMinutes,
            'is_active' => true,
        ]);
        $doctor->specialties()->sync(collect($specialties)->pluck('id')->all());

        foreach ($workingDays as $day) {
            DoctorSchedule::updateOrCreate(
                [
                    'doctor_id' => $doctor->id,
                    'day_of_week' => $day,
                ],
                [
                    'starts_at' => $opensAt,
                    'ends_at' => $closesAt,
                    'slot_minutes' => $consultationMinutes,
                    'is_active' => true,
                    'effective_from' => null,
                    'effective_until' => null,
                ],
            );
        }

        return $doctor;
    }
}
