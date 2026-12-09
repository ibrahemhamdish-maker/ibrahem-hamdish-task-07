# Domain Analysis — Dental Clinic Management API

## 0. Client summary and old-system problems

The client is the manager of a multi-specialty dental clinic complex. Patients book with doctors who work fixed weekly shifts and see patients for a fixed consultation time. The old system only hid buttons on the mobile screen, so the rules were not really enforced.

| Old-system problem | How this API solves it |
|---|---|
| A patient sent a request manually and edited a diagnosis | Medical records can only be written by the assigned doctor, checked server-side by `AppointmentPolicy` |
| Two patients booked the same doctor at the same minute | Booking runs in a transaction with row locks and an interval-overlap check |
| Permissions depended on hidden buttons | Spatie roles/permissions, a Gate and a Policy protect every route and record |
| Responses and errors had different shapes | One JSON envelope for success and one for errors |
| A patient could book outside working hours or in the past | Schedule, slot alignment and future-time checks run in `AppointmentService` |

## 1. Project scope

The system is a REST API for a dental clinic. It manages user authentication, role and permission administration, patient profiles, doctors, specialties, weekly working schedules, appointment booking, attendance, and medical records. A graphical user interface is outside the scope of this repository.

## 2. Actors and responsibilities

| Actor | Responsibilities | Restrictions |
|---|---|---|
| Admin | Manage doctors, specialties, roles, permissions, user-role assignments, appointments, and medical-record review | Cannot remove their own admin role; the system keeps at least one active admin |
| Receptionist | Register patients, create appointments, view clinic appointments, check patients in, record absences, and process cancellations | Cannot read or edit medical records or manage roles and doctors |
| Doctor | View assigned appointments, create/update records for arrived visits, and complete visits | Cannot view another doctor's appointments or edit another doctor's records |
| Patient | Register, view own appointments, book for own profile, and cancel eligible bookings | Cannot book for another patient or view another patient's information; cancellation through the app closes six hours before start |

## 3. Data model

### Entities

- **User**: login identity, contact details, active state, and assigned roles.
- **Patient**: patient-specific details and temporary booking restriction.
- **Doctor**: doctor profile, default specialty, consultation duration, and active state.
- **Specialty**: clinic specialty and active state.
- **DoctorSchedule**: weekly working period, slot length, and effective date range.
- **Appointment**: patient, doctor, specialty, creator, start/end time, status, and attendance/cancellation timestamps.
- **MedicalRecord**: diagnosis, treatment, prescription, and notes for one appointment.
- **Role / Permission**: access-control definitions managed through Spatie Laravel Permission.

### Relationships

```text
User 1 ─── 0..1 Patient
User 1 ─── 0..1 Doctor
User * ─── * Role * ─── * Permission
Doctor * ─── * Specialty       (doctor_specialty)
Doctor 1 ─── * DoctorSchedule
Patient 1 ─── * Appointment
Doctor 1 ─── * Appointment
Specialty 1 ─── * Appointment
User 1 ─── * Appointment       (created_by)
Appointment 1 ─── 0..1 MedicalRecord
Doctor 1 ─── * MedicalRecord
```

`doctors.specialty_id` stores the primary/default specialty. The `doctor_specialty` pivot stores all specialties assigned to a doctor. Appointment records store the specialty selected at booking time, preserving the historical choice even if the doctor's specialty list changes later.

## 4. Appointment lifecycle and status transitions

The task defines six appointment states: `pending`, `confirmed`, `arrived`, `completed`, `cancelled`, and `absent`.

```text
                 ┌───────────────┐
                 │    pending    │  Patient booking
                 └───────┬───────┘
                         │ Reception / admin confirms
                         ▼
                 ┌───────────────┐
                 │   confirmed   │  Staff-created booking starts here
                 └───────┬───────┘
              ┌──────────┼──────────┐
              ▼          ▼          ▼
          cancelled   arrived     absent
                         │
                         ▼
                     completed
```

| Current state | Next state | Who may perform it | Condition |
|---|---|---|---|
| `pending` | `confirmed` | Admin / receptionist | Appointment is still pending |
| `pending` | `cancelled` | Owning patient / admin / receptionist | Patient must meet the six-hour rule; staff can process a late cancellation |
| `confirmed` | `arrived` | Admin / receptionist | Appointment has been confirmed |
| `pending` | `absent` | Admin / receptionist | Appointment start time has passed and it was never confirmed |
| `confirmed` | `absent` | Admin / receptionist | Appointment start time has passed and the appointment remains confirmed |
| `confirmed` | `cancelled` | Owning patient / admin / receptionist | Patient must meet the six-hour rule; staff can process a late cancellation |
| `arrived` | `completed` | Assigned doctor | Medical record must already exist |
| `completed`, `cancelled`, `absent` | No further transition | Nobody | These are terminal states |

- A booking made by a patient starts as `pending` and waits for reception/admin confirmation.
- A booking created by reception or admin starts as `confirmed`.
- A confirmed appointment becomes `arrived` when reception records the patient's arrival.
- Reception/admin can mark a pending or confirmed appointment as `absent` after its start time.
- The assigned doctor saves the medical record and then completes an arrived appointment.
- The assigned doctor may update the existing medical record later; a new record cannot be created for an already completed appointment.

## 5. Booking and availability rules

1. Only an active doctor with an active user account can receive a booking.
2. The specialty selected for the appointment must be active and associated with that doctor.
3. The start time must be in the future.
4. The complete consultation interval must fit within one active schedule for that weekday and effective date.
5. The start time must align with the schedule's `slot_minutes` interval.
6. The schedule slot interval must equal the doctor's consultation duration. This prevents the availability endpoint from returning overlapping candidate slots.
7. Pending, confirmed, and arrived appointments reserve their time interval. Cancelled, absent, and completed appointments do not block a new booking.
8. The same doctor cannot receive overlapping active appointments.
9. The same patient cannot have overlapping active appointments, even with different doctors.
10. A patient with an active restriction cannot self-book or see self-service availability. Reception/admin may still view available slots and book on the patient's behalf. A staff booking does not clear the restriction. Only an administrator may manually clear it; an expired restriction is cleared on the next booking attempt.
11. Booking executes inside a database transaction and locks the doctor, patient, and selected specialty while checking conflicts. MySQL/InnoDB is the intended engine for row-level lock behavior.
12. The public availability endpoint returns future slots based on active weekly schedules and the doctor's existing pending, confirmed, and arrived appointments. For an authenticated patient, it also hides slots that conflict with that patient's own appointments; reception/admin can provide `patient_id` when checking availability for a patient. The booking endpoint repeats all checks server-side; a slot shown as available is not a reservation until booking succeeds.

## 6. Cancellation, attendance, and restriction

- A patient can cancel their own pending or confirmed appointment when at least six hours remain before its start.
- Inside the six-hour window, the patient must contact reception. An authorized receptionist or administrator may process the cancellation.
- Reception or admin can record an absence only after the appointment start time and only while its state is `pending` or `confirmed`.
- Two absences in the preceding 60 days trigger a two-week booking restriction, matching the task sheet.
- A restriction blocks patient self-service booking and hides the patient's self-service availability. Reception/admin can still see available slots and book for the patient; doing so does not remove the restriction.
- Only an administrator with `patients.restrictions.manage` can manually clear a restriction through `POST /api/v1/management/patients/{patient}/booking-restriction/clear`.
- An expired restriction is cleared automatically on the next booking attempt.

## 7. Medical record rules

- Only the doctor assigned to the appointment can create or update its medical record.
- The patient must be marked `arrived` before the doctor can create the record.
- Diagnosis and treatment are required; prescription and notes are optional.
- The assigned doctor may update the existing record later, including after completion. A new record cannot be created for an already completed appointment.
- The doctor completes the appointment only after a medical record exists.
- Patients can read their own record after the appointment is completed.
- Admin can review records. Receptionists cannot read or modify them.

## 8. Authorization matrix

| Action | Admin | Receptionist | Doctor | Patient |
|---|---:|---:|---:|---:|
| Browse active doctors and specialties | Yes | Yes | Yes | Yes |
| Manage doctors and specialties | Yes | No | No | No |
| Manage schedules | Yes | No | No | No |
| Manage roles and permissions | Yes | No | No | No |
| Assign/remove user roles | Yes | No | No | No |
| Register patient profiles | Yes | Yes | No | Self-registration |
| Create appointments | Yes | Yes | No | Own profile |
| List clinic appointments | Yes | Yes | No | No |
| List assigned appointments | Yes | Yes (all clinic appointments) | Own only | Own only |
| Record arrival / absence | Yes | Yes | No | No |
| Cancel pending or confirmed appointment | Yes | Yes | No | Own eligible appointment |
| Clear a patient's booking restriction | Yes | No | No | No |
| Read medical records | Yes | No | Assigned doctor only | Own completed visit only |
| Create/update medical records | No | No | Assigned doctor only | No |
| Complete appointment | No | No | Assigned doctor only | No |

Record-level checks are enforced by `AppointmentPolicy`. Management and reception workflows are protected by role permissions. The doctor and patient list endpoints scope records to the authenticated actor.

## 9. Main security controls

- Signed JWT bearer tokens protect authenticated API routes. Tokens are invalidated on logout, and the active-account middleware rejects tokens belonging to deactivated accounts.
- Spatie roles and permissions protect administrative operations. A Gate (`manage-clinic-access`) restricts user-role and permission administration to an administrator with the matching permission. Administrators can adjust permissions on existing core roles, while core role names/records and system permissions used by routes are protected from renaming or deletion. The admin role must retain `roles.manage`, and the last active administrator cannot be demoted. Form Request classes validate API input and return a consistent JSON error structure.
- Policies enforce appointment ownership and assigned-doctor access.
- Validation is performed at API boundaries.
- Registration and login endpoints are rate limited.
- Passwords are stored using Laravel's hashed password cast / hashing service.
- Medical-record routes do not grant receptionist access.
- Doctor deactivation preserves historical appointment and medical-record data.
- Production deployment must use HTTPS, protected secrets, least-privilege database credentials, backups, audit logging, and suitable medical-data privacy controls.


## 10. Query efficiency and pagination

Appointment listing eager-loads `patient.user`, `doctor.user`, and `specialty` before pagination. Doctor listing eager-loads the user name and specialty relationships. Patient and management listings also eager-load the profile relationships they return. Paginating at 20 records per page prevents the API from loading the entire clinic history in one response and reduces N+1 query behavior.

## 11. Unified JSON response format

Every API success response uses the same envelope:

```json
{
  "success": true,
  "message": "Request completed successfully.",
  "data": {}
}
```

Every API error response uses the same envelope:

```json
{
  "success": false,
  "message": "The submitted data is invalid.",
  "errors": {}
}
```

The API response middleware wraps successful controller responses. The exception renderer handles authentication, authorization, missing resources, and HTTP errors. Form Requests return the same validation error structure.

## 12. Customer questions and implementation assumptions

The following questions should be confirmed with the clinic owner. The current implementation uses the stated assumptions so the workflow remains consistent and testable.

| Question for the clinic | Current implementation assumption |
|---|---|
| Should a patient booking become active immediately, or wait for reception approval? | Patient-created bookings start as `pending`; reception/admin confirms them. Staff-created bookings start as `confirmed`. |
| Can reception cancel an appointment less than six hours before its start? | Yes. The six-hour restriction applies to patient self-service cancellation; reception/admin can process a late cancellation. |
| Should an unconfirmed pending appointment count as a patient absence? | Yes. A pending or confirmed appointment can be marked `absent` after its start time, so the restriction rule cannot be bypassed by an unconfirmed booking. |
| Can a doctor work in more than one specialty? | Yes. The doctor-specialty relationship is many-to-many, with one primary specialty retained for default booking. |
| Are holidays and one-off schedule changes part of this delivery? | No. The current schedule supports recurring weekdays and effective date ranges; holiday exceptions are outside the current scope. |
| Can the assigned doctor correct an existing medical record after completing the appointment? | Yes. The doctor can update an existing record, but cannot create a new record after completion. |
| Should a patient be able to read their own medical record before the visit is completed? | No. Patient access is allowed after the appointment reaches `completed`; admin and the assigned doctor have their own access rules. |

## 13. Rule enforcement and API responses

| Business rule | Enforcement point | Response when the rule is broken |
|---|---|---|
| Inactive doctor or inactive specialty cannot be booked | `AppointmentService` inside the booking transaction | HTTP 422 with a field-level validation message |
| Appointment must be future and fit the doctor's schedule | `StoreAppointmentRequest` and `AppointmentService` | HTTP 422 |
| Doctor or patient cannot have overlapping active appointments | `AppointmentService` with doctor/patient row locks | HTTP 422 |
| Restricted patient cannot book | `AppointmentService` | HTTP 422 |
| Patient cannot cancel inside six hours | `AppointmentService` | HTTP 422; reception/admin can process it |
| User cannot access another patient's or doctor's appointment | `AppointmentPolicy` | HTTP 403 |
| Reception cannot access medical records | `AppointmentPolicy` | HTTP 403 |
| Doctor cannot complete a visit without a medical record | `AppointmentService` | HTTP 422 |
| Invalid request fields | API Form Request classes | HTTP 422 with a consistent `message` and `errors` JSON structure |

## 14. Tests and verification strategy

Feature tests cover JWT login/logout, patient booking, doctor-time conflicts, patient-time conflicts across doctors, role-scoped appointment access, cancellation cutoff behavior, staff cancellation, absence restrictions, staff booking for restricted patients, staff availability for restricted patients, administrator restriction removal, protection of system permissions, role assignment, schedule overlap prevention, and medical-record access. Run them with `php artisan test`.

SQLite feature tests do not prove row-level locking under concurrent production requests. Use MySQL/InnoDB and perform concurrent booking checks against the target environment before deployment.

## 15. Scope boundaries and assumptions

- The deliverable is a REST API backend; no graphical dashboard is included.
- Weekly schedules support recurring weekday periods and effective date ranges. Public holidays and one-off schedule exceptions are not modeled.
- An absence restriction lasts two weeks because that duration is specified in the task sheet.
- Database-level concurrency behavior depends on the selected database engine; MySQL/InnoDB is the target for this implementation.
