# Design Decisions

## 1. API-only delivery

The task requests a RESTful backend. The project therefore exposes JSON endpoints and does not include a browser dashboard. This keeps the delivery focused on database design, validation, authorization, and business rules.

## 2. Authentication

The API uses signed JSON Web Tokens through the Laravel JWT guard. The login endpoint issues an access token, protected routes validate it through `auth:api`, logout blacklists the current token, and a separate active-account middleware rejects tokens for deactivated users. The JWT signing secret is stored only in `.env`.

## 3. User profiles

A single `users` table stores authentication details. A user may have one patient profile or one doctor profile. Receptionist and administrator accounts do not require either profile. This avoids duplicating login credentials across domain tables.

## 4. Multiple doctor specialties

A doctor may work in more than one specialty. The `doctor_specialty` pivot table represents this many-to-many relationship. `doctors.specialty_id` remains the primary/default specialty used when a booking request omits `specialty_id`. The specialty chosen for each appointment is saved on the appointment itself.

## 5. Schedule representation

A `doctor_schedules` row represents a recurring weekday interval with optional effective start and end dates. The slot interval must equal the doctor's consultation duration. Overlapping active schedule periods for the same weekday and intersecting effective dates are rejected.

The current model does not represent public holidays or one-off exceptions. Those can be added later through a separate schedule-exceptions table without changing the appointment model.

## 6. Appointment interval and conflict detection

Every appointment stores both `starts_at` and `ends_at`. Conflict detection uses interval intersection:

```text
existing.starts_at < requested.ends_at
AND existing.ends_at > requested.starts_at
```

Only `pending`, `confirmed`, and `arrived` appointments reserve a time. Completed, cancelled, and absent appointments do not reserve future availability.

Booking runs in a transaction and locks the doctor and patient rows. Locking the doctor serializes competing bookings for one doctor. Locking the patient serializes bookings for one patient across different doctors. The selected specialty is also locked while its active state is checked. This behavior is intended for MySQL/InnoDB and must be verified on the deployment database.

## 7. Cancellation and absence policy

Patients may cancel their own pending or confirmed appointment at least six hours before its start. Within six hours, the patient must contact reception; authorized reception staff or an administrator can process the cancellation. Two absences in a rolling 60-day period trigger a two-week self-service booking restriction. Reception/admin may still book on the patient's behalf, and only an administrator may manually clear the restriction.

## 8. Medical record lifecycle

Medical records are linked one-to-one with appointments. Only the assigned doctor can create a record after the appointment is marked arrived. Diagnosis and treatment are required. The doctor completes the appointment after saving the record. The assigned doctor may update that existing record later; a new record cannot be created for an already completed appointment. Patients can read their own record after completion; reception staff cannot access it.

## 9. Historical data preservation

A doctor with historical appointments is deactivated rather than hard-deleted. The doctor account is disabled, existing JWTs are rejected by the active-account middleware, and future schedules are disabled. Past appointments and medical records remain available for authorized review.

## 10. Query efficiency

Appointment lists eager-load the patient user, doctor user, and specialty, then paginate by 20 records. Doctor and patient lists eager-load the relationships they expose to avoid N+1 queries.

## 11. Unified API responses

A response middleware wraps successful JSON responses in a shared `success`, `message`, and `data` envelope. API exceptions and Form Request validation errors use `success: false`, `message`, and `errors`.

## 12. Authorization approach

Form Request classes validate input and provide a consistent JSON validation-error format. Spatie permissions protect groups of administrative and reception operations. A Gate restricts role and permission administration to an administrator. `AppointmentPolicy` handles record-level decisions such as viewing an appointment, cancelling it, and editing its medical record. Both layers are used because a role-level permission alone cannot determine whether a specific appointment belongs to a patient or doctor.


---

## 13. Where the booking validation lives and why

Format checks (types, required fields, dates) live in Form Request classes. Business rules (schedule fit, slot alignment, conflicts, restriction, cancellation window, status transitions) live in `AppointmentService`. They run inside the same database transaction that holds the row locks, so a rule cannot pass at validation time and then fail by the time the row is written. Keeping them out of controllers also lets every endpoint and the tests reuse one implementation.

## 14. Discoveries made while coding that were not in the analysis

- A booking made by a patient stays `pending`. If only confirmed appointments could be marked absent, an unconfirmed booking would bypass the two-absence restriction, so `markAbsent` accepts both `pending` and `confirmed`.
- Spatie roles and permissions are stored under the `web` guard, while the `auth:api` middleware switches the default guard to `api` for the request. The `User` model therefore pins `$guard_name = 'web'` so permission and role lookups behave the same under the JWT guard.
- The availability endpoint could return overlapping candidate slots when the slot length differed from the consultation length, so schedule `slot_minutes` must equal the doctor's `consultation_minutes`.
- A restriction can expire without anyone clearing it, so it is cleared automatically on the next booking attempt.
- Deleting a doctor with history would destroy medical records, so doctors are deactivated instead.
- Staff booking for a restricted patient must not lift the restriction, so the flag is left untouched in that case.

# Entity Relationship Diagram

The diagram describes the main relational structure used by the API. Laravel's Spatie Permission package provides the role and permission pivot tables shown below.

```mermaid
erDiagram
    USERS ||--o| PATIENTS : has
    USERS ||--o| DOCTORS : has
    USERS ||--o{ APPOINTMENTS : creates
    DOCTORS ||--o{ APPOINTMENTS : attends
    PATIENTS ||--o{ APPOINTMENTS : books
    SPECIALTIES ||--o{ APPOINTMENTS : selected_for
    DOCTORS ||--o{ DOCTOR_SCHEDULES : works
    DOCTORS ||--o{ DOCTOR_SPECIALTY : assigned
    SPECIALTIES ||--o{ DOCTOR_SPECIALTY : includes
    APPOINTMENTS ||--o| MEDICAL_RECORDS : documents
    DOCTORS ||--o{ MEDICAL_RECORDS : writes
    USERS ||--o{ MODEL_HAS_ROLES : assigned
    ROLES ||--o{ MODEL_HAS_ROLES : grants
    ROLES ||--o{ ROLE_HAS_PERMISSIONS : contains
    PERMISSIONS ||--o{ ROLE_HAS_PERMISSIONS : assigned

    USERS {
        bigint id PK
        string name
        string email UK
        string phone
        string password
        boolean is_active
    }
    PATIENTS {
        bigint id PK
        bigint user_id FK
        date date_of_birth
        string gender
        text address
        boolean is_booking_restricted
        datetime restricted_until
    }
    DOCTORS {
        bigint id PK
        bigint user_id FK
        bigint specialty_id FK
        int consultation_minutes
        boolean is_active
    }
    SPECIALTIES {
        bigint id PK
        string name UK
        text description
        boolean is_active
    }
    DOCTOR_SPECIALTY {
        bigint doctor_id FK
        bigint specialty_id FK
    }
    DOCTOR_SCHEDULES {
        bigint id PK
        bigint doctor_id FK
        tinyint day_of_week
        time starts_at
        time ends_at
        int slot_minutes
        date effective_from
        date effective_until
        boolean is_active
    }
    APPOINTMENTS {
        bigint id PK
        bigint patient_id FK
        bigint doctor_id FK
        bigint specialty_id FK
        bigint created_by FK
        datetime starts_at
        datetime ends_at
        string status
        datetime arrived_at
        datetime checked_out_at
    }
    MEDICAL_RECORDS {
        bigint id PK
        bigint appointment_id FK
        bigint doctor_id FK
        text diagnosis
        text treatment
        text prescription
        text notes
    }
    ROLES {
        bigint id PK
        string name
        string guard_name
    }
    PERMISSIONS {
        bigint id PK
        string name
        string guard_name
    }
    MODEL_HAS_ROLES {
        bigint role_id FK
        bigint model_id
        string model_type
    }
    ROLE_HAS_PERMISSIONS {
        bigint role_id FK
        bigint permission_id FK
    }
}
```

## Relationship notes

- `users` stores authentication data once. A user can have a patient profile or a doctor profile.
- `doctors.specialty_id` is the doctor's primary specialty. `doctor_specialty` supports additional specialties.
- `appointments.specialty_id` records the specialty chosen for that particular visit.
- `doctor_schedules` is separate from `appointments` because it defines recurring availability, while appointments are actual reservations.
- `medical_records` is separate from `appointments` to keep clinical data behind stricter authorization rules and to allow one medical record per appointment.
- `appointments.created_by` records whether the appointment was created by a patient, receptionist, or administrator.
