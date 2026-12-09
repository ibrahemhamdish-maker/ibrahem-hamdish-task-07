# Task 07 — Dental Clinic Management REST API

A Laravel 12 REST API for managing a dental clinic. The application covers authentication, role-based access, doctors and their specialties, weekly working hours, patient registration, appointment booking, attendance, and medical records. It is an API backend; no graphical dashboard is included.

## 1. Requirements

- PHP 8.2 or later
- Composer 2
- PHP Sodium extension (`ext-sodium`) for the JWT signing dependency
- MySQL 8+ with InnoDB for local integration and row-level booking locks
- SQLite is used by the automated feature tests

## 2. Installation

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan jwt:secret
```

Create a database named `dental_clinic`, then set the database connection details in `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=dental_clinic
DB_USERNAME=root
DB_PASSWORD=
QUEUE_CONNECTION=sync
```

Run the migrations and seed the local demonstration data:

```bash
php artisan migrate --seed
php artisan serve
```

The API base URL is `http://127.0.0.1:8000/api/v1`. The `jwt:secret` command fills `JWT_SECRET` in `.env`; keep this value private and do not commit it.

All API responses use the same envelope. A success response looks like:

```json
{
  "success": true,
  "message": "Request completed successfully.",
  "data": {}
}
```

An error response uses `success: false`, `message`, and `errors`. Send `Accept: application/json` with API requests. Authentication uses signed JWT bearer tokens. Protected routes require the token returned by `/login`:

```http
Authorization: Bearer YOUR_TOKEN
```

## 3. Local demonstration accounts

The database seeder creates these accounts. Their shared initial password is `ChangeMe-12345`.

| Role | Email | Notes |
|---|---|---|
| Admin | `admin@example.test` | Full administration access |
| Receptionist | `reception@example.test` | Patient and appointment workflow |
| Doctor | `doctor@example.test` | General Dentistry and Orthodontics; 30-minute consultations |
| Doctor | `doctor2@example.test` | Endodontics and General Dentistry; 45-minute consultations |
| Patient | `patient@example.test` | Normal patient account |
| Patient | `patient2@example.test` | Normal patient account |
| Patient | `patient3@example.test` | Demonstration account currently restricted after two seeded absences |

The seeder also creates three specialties and different weekly schedules for the two doctors. These accounts and their sample data are for local testing only. Change or remove them before deployment. Never commit `.env`, real credentials, or patient records.

## 4. Roles

- **Admin:** manages doctors, specialties, roles, permissions, and role assignments. Can review all appointments and medical records.
- **Receptionist:** registers patients, books appointments, views clinic appointments, checks patients in, records absences, and handles appointment cancellations including requests made inside the six-hour patient cancellation window.
- **Doctor:** views only appointments assigned to their doctor profile, records diagnosis and treatment, and completes arrived appointments after saving the medical record.
- **Patient:** registers an account, books only for their own patient profile, views their own appointments, and cancels their own eligible appointments.

## 5. API endpoints

All paths below are relative to `/api/v1`.

### Authentication and public directory

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/register` | Public | Register a patient account and profile |
| POST | `/login` | Public | Issue a signed JWT access token |
| GET | `/specialties` | Public | List active specialties |
| GET | `/doctors` | Public | List active doctors; optional `specialty_id` filter |
| GET | `/doctors/{doctor}` | Public | View a doctor profile and weekly schedule |
| GET | `/doctors/{doctor}/schedules` | Public | View weekly working periods |
| GET | `/doctors/{doctor}/availability?date=YYYY-MM-DD` | Public / optional JWT | List available slots; patients see their own conflicts and restricted patients see no self-service slots, while admin/reception may supply `patient_id` and still see slots for restricted patients |
| GET | `/me` | Authenticated | View the current account and assigned roles |
| POST | `/logout` | Authenticated | Invalidate the current JWT |
| POST | `/refresh` | Authenticated | Refresh the current JWT before its refresh window expires |

### Patients

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/patients` | Admin / receptionist | Search and list patient profiles |
| POST | `/patients` | Admin / receptionist | Create a patient account and profile; an initial password is required |
| PUT | `/patients/{patient}` | Admin / receptionist | Update basic patient details |

### Appointments and attendance

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| GET | `/appointments` | Authenticated | List appointments scoped to the caller's role |
| POST | `/appointments` | Admin / receptionist / patient | Book an appointment |
| GET | `/appointments/{appointment}` | Authorized owner or staff | View appointment details |
| POST | `/appointments/{appointment}/cancel` | Admin / receptionist / owning patient | Cancel a pending or confirmed appointment |
| POST | `/appointments/{appointment}/confirm` | Admin / receptionist | Confirm a patient-created pending appointment |
| POST | `/appointments/{appointment}/check-in` | Admin / receptionist | Move a confirmed appointment to arrived |
| POST | `/appointments/{appointment}/absent` | Admin / receptionist | Mark a pending or confirmed appointment absent after its start time |
| POST | `/appointments/{appointment}/complete` | Assigned doctor | Complete an arrived appointment after saving its medical record |
| GET | `/appointments/{appointment}/medical-record` | Admin / assigned doctor / owning patient after completion | Read a medical record |
| PUT | `/appointments/{appointment}/medical-record` | Assigned doctor | Add the record after check-in or update the existing record later |

### Doctor schedules

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/doctors/{doctor}/schedules` | Admin | Add a weekly working period |
| PUT | `/doctors/{doctor}/schedules/{schedule}` | Admin | Update a working period |
| DELETE | `/doctors/{doctor}/schedules/{schedule}` | Admin | Delete a working period |

### Administration

The following endpoints require the matching management permission. Patient updates use `patients.manage`; patient creation uses `patients.create`.

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| GET/POST | `/management/doctors` | `doctors.manage` | List or create doctors |
| PUT/DELETE | `/management/doctors/{doctor}` | `doctors.manage` | Update or deactivate a doctor; deactivation preserves history |
| GET/POST | `/management/specialties` | `doctors.manage` | List or create specialties |
| PUT/DELETE | `/management/specialties/{specialty}` | `doctors.manage` | Update or delete an unused specialty |
| GET | `/management/users` | `roles.manage` | List users and their roles |
| POST | `/management/users/{user}/roles` | `roles.manage` | Assign or replace a user's role |
| DELETE | `/management/users/{user}/roles/{role}` | `roles.manage` | Remove a role from a user |
| POST | `/management/patients/{patient}/booking-restriction/clear` | Admin + `patients.restrictions.manage` | Manually clear a patient's booking restriction |
| GET/POST | `/management/roles` | `roles.manage` | Search/list or create roles; supports `search` and `permission` filters |
| GET | `/management/roles/{role}` | `roles.manage` | View one role with its assigned permissions |
| PUT/DELETE | `/management/roles/{role}` | `roles.manage` | Update or delete a non-core role |
| GET/POST | `/management/permissions` | `roles.manage` | Search/list or create permissions; supports a `search` filter |
| PUT/DELETE | `/management/permissions/{permission}` | `roles.manage` | Update or delete a permission |

Core roles (`admin`, `doctor`, `patient`, `receptionist`) cannot be renamed or deleted, but the administrator can add or remove permissions on an existing core role. System permissions used by application routes cannot be renamed or deleted. The administrator role must retain `roles.manage`, and at least one active administrator must remain. A user must have a doctor profile before receiving the doctor role. The system prevents an administrator from removing their own admin role and preserves at least one active administrator.

## 6. Booking request example

```json
{
  "patient_id": 1,
  "doctor_id": 1,
  "specialty_id": 1,
  "starts_at": "2027-01-04 10:00:00",
  "reason": "Routine examination"
}
```

Patients must submit their own `patient_id`; the API rejects attempts to book for another patient. Receptionists and administrators may book for a patient. `specialty_id` is optional and defaults to the doctor's primary specialty. If provided, it must be an active specialty linked to the doctor.

## 7. Business rules

Appointment statuses are `pending`, `confirmed`, `arrived`, `completed`, `cancelled`, and `absent`. Patient-created bookings start as pending; receptionist/admin bookings start as confirmed.


1. The doctor profile and its user account must both be active.
2. The selected specialty must be active and linked to the doctor.
3. The appointment must be in the future and fit completely inside an active weekly schedule and its effective date range.
4. Appointment start times must align with the schedule's slot interval, and the slot interval must match the doctor's consultation duration.
5. Active pending, confirmed, or arrived appointments cannot overlap for the same doctor.
6. A patient cannot have overlapping pending, confirmed, or arrived appointments, even with different doctors.
7. A patient with an active booking restriction cannot book through their own account or see self-service availability. Reception/admin can still view available slots and book on the patient's behalf. Staff booking does not remove the active restriction. Only an administrator can clear it manually; expired restrictions are cleared automatically on the next booking attempt.
8. Patients may cancel a pending or confirmed appointment only when at least six hours remain. Inside that period, they must contact reception; an authorized receptionist or administrator can process the cancellation.
9. Reception or admin confirms pending appointments, records arrival for confirmed appointments, and marks a pending or confirmed appointment absent after its start time.
10. Two absences within a rolling 60-day period trigger a two-week booking restriction, as specified in the task sheet.
11. Only the assigned doctor can create a medical record after check-in. The assigned doctor may later update that existing record for the same appointment.
12. The assigned doctor completes the appointment after saving the medical record. The API does not automatically complete appointments, so it cannot bypass the doctor's documentation step.
13. A patient can read the medical record for their own appointment only after the appointment is completed. Receptionists cannot read medical records.
14. Deactivating a doctor preserves their historical appointments and medical records.

## 8. Automated tests

Run the feature tests with:

```bash
vendor/bin/phpunit
```

Import [`Postman_Collection.json`](Postman_Collection.json) into Postman. Login requests populate the JWT collection variables. Before running the collection, start the API, migrate and seed the database, confirm the `baseUrl` variable, and use future appointment dates that match the seeded doctors’ schedules. Run the authentication requests first, then patients, doctors and specialties, appointments, medical records, roles and permissions, and finally logout.

The test environment uses in-memory SQLite. These tests check application rules but do not prove production-grade concurrency behavior. Appointment and doctor list endpoints eager-load the related patient, doctor, user, and specialty records, then paginate results to reduce repeated queries and avoid loading the full history at once. Run the application against the intended MySQL/InnoDB database and perform concurrent booking tests before deployment.

## 9. Git workflow and delivery

See [`ANALYSIS.md`](ANALYSIS.md) for the requirements analysis and business rules. See [`DESIGN.md`](DESIGN.md) for the database design, entity relationship diagram, and implementation decisions. The API request collection is provided in [`Postman_Collection.json`](Postman_Collection.json).


Commit the Laravel source, migrations, seeders, tests, and documentation. Do not commit `.env`, `vendor/`, real database dumps, logs, cache files, or real patient information. Keep `.env.example` with placeholders only.

```bash
git init
git add .
git commit -m "Implement dental clinic management API"
git branch -M main
git remote add origin YOUR_REPOSITORY_URL
git push -u origin main
```

## 10. Security and operational notes

Use HTTPS, strong environment-specific credentials, `APP_DEBUG=false` outside local development, database backups, audit logging for medical-record access, rate limiting, and least-privilege database credentials. Do not use demonstration accounts or sample patient data in a public deployment. Review applicable privacy requirements before storing real medical data.

## 11. Current scope boundaries

- This repository provides the REST API only; it does not include a browser-based dashboard.
- Weekly schedules do not yet include holidays or one-off schedule exceptions.
- Database row locks are used during booking. Their concurrency behavior must be verified on the target database engine; SQLite feature tests are not a substitute for that check.
