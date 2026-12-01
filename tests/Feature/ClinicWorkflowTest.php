<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Branch;
use App\Models\DentalRecord;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\QueueEntry;
use App\Models\Receipt;
use App\Models\RfidCard;
use App\Models\Service;
use App\Models\SmsLog;
use App\Models\User;
use Carbon\Constants\UnitValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClinicWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function generalTriasBranchId(): int
    {
        return (int) Branch::query()->where('slug', 'general-trias')->firstOrFail()->id;
    }

    public function test_public_registration_creates_a_patient_account_only(): void
    {
        Mail::fake();

        $response = $this->post(route('register.store'), [
            'name' => 'Jamie Patient',
            'date_of_birth' => '1990-03-10',
            'gender' => 'prefer_not_to_say',
            'branch_id' => $this->generalTriasBranchId(),
            'phone' => '09170000000',
            'email' => 'jamie@example.test',
            'address' => 'Clinic Street',
            'emergency_contact' => '09171111111',
            'role' => 'admin',
            'password' => 'Secure-password-123!',
            'password_confirmation' => 'Secure-password-123!',
        ]);

        $user = User::where('email', 'jamie@example.test')->firstOrFail();

        $response->assertRedirectToRoute('verification.notice')
            ->assertSessionHas('verification_user_id', $user->id);
        $this->get(route('verification.notice'))
            ->assertSee('Verify Your Email')
            ->assertSee('jamie@example.test');
        $this->assertSame('patient', $user->role);
        $this->assertNull($user->email_verified_at);
        $this->assertMatchesRegularExpression('/^P-\d{4}-\d{5}$/', $user->patient->patient_number);
        $this->assertSame($this->generalTriasBranchId(), $user->patient->branch_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'patient_registered']);
        $this->assertGuest();
    }

    public function test_public_registration_requires_a_branch_selection(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'No Branch Patient',
            'date_of_birth' => '1990-03-10',
            'gender' => 'prefer_not_to_say',
            'phone' => '09170000000',
            'email' => 'no.branch@example.test',
            'address' => 'Clinic Street',
            'password' => 'Secure-password-123!',
            'password_confirmation' => 'Secure-password-123!',
        ]);

        $response->assertSessionHasErrors('branch_id');
        $this->assertDatabaseMissing('users', ['email' => 'no.branch@example.test']);
        $this->assertDatabaseCount('patients', 0);
    }

    public function test_public_registration_rejects_a_branch_that_does_not_exist(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'Invalid Branch Patient',
            'date_of_birth' => '1990-03-10',
            'gender' => 'prefer_not_to_say',
            'branch_id' => 99999999,
            'phone' => '09170000000',
            'email' => 'invalid.branch@example.test',
            'address' => 'Clinic Street',
            'password' => 'Secure-password-123!',
            'password_confirmation' => 'Secure-password-123!',
        ]);

        $response->assertSessionHasErrors('branch_id');
        $this->assertDatabaseMissing('users', ['email' => 'invalid.branch@example.test']);
        $this->assertDatabaseCount('patients', 0);
    }

    public function test_login_page_displays_password_toggle_controls(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Doc Brigs Dental Care')
            ->assertSee(asset('images/landing/doc-brigs-dental-care-logo.jpg'), false)
            ->assertSee('alt="Doc Brigs Dental Care logo"', false)
            ->assertSee('data-password-toggle', false)
            ->assertSee('Show password', false)
            ->assertSee('type="password"', false);
    }

    public function test_registration_page_displays_independent_password_toggle_controls(): void
    {
        $this->get(route('register'))
            ->assertOk()
            ->assertSee('Doc Brigs Dental Care')
            ->assertSee('data-password-toggle', false)
            ->assertSee('Show password', false)
            ->assertSee('name="password_confirmation"', false)
            ->assertSee('name="branch_id"', false)
            ->assertSee('General Trias Branch')
            ->assertSee('Dasmariñas Branch')
            ->assertSee('Trece Branch')
            ->assertSee('minlength="8"', false)
            ->assertSee('maxlength="11"', false)
            ->assertSee('pattern="[0-9]{1,11}"', false)
            ->assertSee('type="email"', false)
            ->assertSee('sm:grid-cols-2', false)
            ->assertSee('At least 8 characters, one capital letter, and one special character.')
            ->assertSee('type="password"', false);
    }

    public function test_staff_can_register_a_walk_in_patient_and_receive_selectable_account_data(): void
    {
        $branch = Branch::factory()->create();
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($staff)
            ->get(route('appointments.index'))
            ->assertSee('aria-label="Register walk-in patient"', false)
            ->assertSee('aria-labelledby="walk-in-patient-dialog-title"', false)
            ->assertSee('data-walk-in-patient-form>', false)
            ->assertSee('Cancel')
            ->assertDontSee('aria-label="Close registration form"', false);

        $response = $this->postJson(route('clinic.patients.store'), [
            'name' => 'Walk-in Registration Patient',
            'date_of_birth' => '1990-03-10',
            'gender' => 'prefer_not_to_say',
            'phone' => '09170000000',
            'email' => 'walk.in.patient@example.test',
            'address' => 'Clinic Street',
            'password' => 'Abcdef1!',
            'password_confirmation' => 'Abcdef1!',
        ])->assertCreated();

        $patient = Patient::query()
            ->whereHas('user', fn ($query) => $query->where('email', 'walk.in.patient@example.test'))
            ->firstOrFail();

        $response
            ->assertJsonPath('patient.id', $patient->id)
            ->assertJsonPath('patient.label', $patient->patient_number.' · '.$patient->user->name)
            ->assertJsonPath('patient.search', $patient->patient_number.' '.$patient->user->name);

        $this->assertDatabaseHas('patients', [
            'id' => $patient->id,
            'branch_id' => $branch->id,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $patient->user_id,
            'role' => 'patient',
            'email' => 'walk.in.patient@example.test',
        ]);
    }

    public function test_patient_appointment_page_does_not_offer_walk_in_patient_registration(): void
    {
        $patient = $this->createPatient('P-2026-00156');

        $this->actingAs($patient->user)
            ->get(route('appointments.index'))
            ->assertDontSee('aria-label="Register walk-in patient"', false)
            ->assertDontSee('aria-labelledby="walk-in-patient-dialog-title"', false);
    }

    public function test_staff_cannot_create_a_patient_account_with_a_password_without_a_special_character(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)
            ->get(route('clinic.patients.create'))
            ->assertOk()
            ->assertSee('data-password-toggle', false)
            ->assertSee('minlength="8"', false)
            ->assertSee('At least 8 characters, one capital letter, and one special character.');

        $this->post(route('clinic.patients.store'), [
            'name' => 'Weak Password Patient',
            'date_of_birth' => '1990-03-10',
            'gender' => 'prefer_not_to_say',
            'phone' => '09170000000',
            'email' => 'weak.patient@example.test',
            'address' => 'Clinic Street',
            'password' => 'Abcdef12',
            'password_confirmation' => 'Abcdef12',
        ])->assertSessionHasErrors([
            'password' => 'The password field must contain at least one symbol.',
        ]);

        $this->assertDatabaseMissing('users', ['email' => 'weak.patient@example.test']);
    }

    public function test_staff_cannot_create_a_patient_account_with_a_contact_number_over_eleven_digits(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)
            ->post(route('clinic.patients.store'), [
                'name' => 'Long Contact Patient',
                'date_of_birth' => '1990-03-10',
                'gender' => 'prefer_not_to_say',
                'phone' => '091700000001',
                'email' => 'long.contact@example.test',
                'address' => 'Clinic Street',
                'password' => 'Abcdef1!',
                'password_confirmation' => 'Abcdef1!',
            ])
            ->assertSessionHasErrors([
                'phone' => 'The phone field must not be greater than 11 characters.',
            ]);

        $this->assertDatabaseMissing('users', ['email' => 'long.contact@example.test']);
    }

    public function test_patient_cannot_open_clinic_patient_records(): void
    {
        $patientUser = User::factory()->create(['role' => 'patient']);
        Patient::create([
            'user_id' => $patientUser->id,
            'patient_number' => 'P-2026-00001',
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Test address',
        ]);

        $this->actingAs($patientUser)
            ->get(route('clinic.patients.index'))
            ->assertForbidden();
    }

    public function test_patient_directory_shows_each_patients_assigned_branch(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $branch = Branch::factory()->create(['name' => 'Patient Directory Test Branch']);
        $patient = $this->createPatient('P-2026-00153');
        $patient->update(['branch_id' => $branch->id]);
        $unassignedPatient = $this->createPatient('P-2026-00154');

        $this->actingAs($admin)
            ->get(route('clinic.patients.index'))
            ->assertSee($patient->user->name)
            ->assertSee('Patient Directory Test Branch')
            ->assertSee($unassignedPatient->user->name)
            ->assertSee('Not assigned');
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_remove_patient_access_while_retaining_clinic_records(string $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00030');
        $patientUser = $patient->user;
        $appointment = Appointment::factory()->for($patient)->create();
        $dentalRecord = DentalRecord::factory()
            ->for($patient)
            ->for($appointment)
            ->create();
        DB::table('email_verification_tokens')->insert([
            'user_id' => $patientUser->id,
            'token_hash' => str_repeat('a', 64),
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
        ]);
        DB::table('sessions')->insert([
            'id' => 'patient-session-'.$patientUser->id,
            'user_id' => $patientUser->id,
            'payload' => 'session-payload',
            'last_activity' => now()->timestamp,
        ]);

        $response = $this->actingAs($actor)->delete(route('clinic.patients.destroy', $patient), [
            'confirmation' => $patient->patient_number,
        ]);

        $response->assertRedirectToRoute('clinic.patients.index')
            ->assertSessionHas('status', 'Patient access removed. Profile details were pseudonymized; clinic records were retained.');
        $this->assertFalse($patientUser->fresh()->is_active);
        $this->assertSame('Removed Patient '.$patientUser->id, $patientUser->fresh()->name);
        $this->assertSame('removed-patient-'.$patientUser->id.'@example.invalid', $patientUser->fresh()->email);
        $this->assertNull($patientUser->fresh()->phone);
        $this->assertNull($patient->fresh()->date_of_birth);
        $this->assertNull($patient->fresh()->gender);
        $this->assertNull($patient->fresh()->address);
        $this->assertNull($patient->fresh()->emergency_contact);
        $this->assertModelExists($patient->fresh());
        $this->assertModelExists($appointment->fresh());
        $this->assertModelExists($dentalRecord->fresh());
        $this->assertDatabaseMissing('email_verification_tokens', ['user_id' => $patientUser->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'patient-session-'.$patientUser->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'patient_access_removed',
            'module' => 'patients',
            'record_type' => 'Patient',
            'record_id' => (string) $patient->id,
        ]);
    }

    public static function clinicStaffRoles(): array
    {
        return [
            'admin' => ['admin'],
            'staff doctor' => ['staff'],
        ];
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_starting_a_visit_redirects_to_the_highlighted_appointment_for_staff_and_admin(string $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00061');
        $service = Service::factory()->create();
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'waiting',
        ]);
        $otherAppointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        QueueEntry::factory()->for($appointment)->create(['status' => 'called']);
        $filters = [
            'branch_id' => (string) $appointment->branch_id,
            'search' => $patient->user->name,
            'date' => $appointment->starts_at->toDateString(),
            'status' => 'in_consultation',
            'appointment_id' => $appointment->id,
        ];
        $transitionUrl = route('appointments.transition', [$appointment, 'consult']).'?'.http_build_query([
            'branch_id' => $filters['branch_id'],
            'search' => $filters['search'],
        ]);

        $this->actingAs($actor)
            ->post($transitionUrl)
            ->assertRedirect(route('clinic.appointment-records', $filters).'#appointment-'.$appointment->id)
            ->assertSessionHas('status', 'Appointment updated to in consultation.');

        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'in_consultation']);
        $this->assertDatabaseHas('queue_entries', ['appointment_id' => $appointment->id, 'status' => 'in_consultation']);

        $this->get(route('clinic.appointment-records', $filters))
            ->assertSee('id="appointment-'.$appointment->id.'"', false)
            ->assertSee('bg-amber-50')
            ->assertSee('Dental record')
            ->assertDontSee('id="appointment-'.$otherAppointment->id.'"', false);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_saving_a_dental_record_returns_to_the_same_appointment_with_create_bill_available(string $role): void
    {
        $this->travelTo(Carbon::parse('2026-10-20 08:00:00', config('clinic.timezone')));
        $actor = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00062');
        $appointment = Appointment::factory()->for($patient)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        $otherAppointment = Appointment::factory()->for($patient)->create([
            'status' => 'in_consultation',
        ]);
        $filters = [
            'branch_id' => (string) $appointment->branch_id,
            'search' => $patient->user->name,
        ];
        $followUpDate = '2026-11-17';
        $listFilters = [
            ...$filters,
            'date' => $appointment->starts_at->toDateString(),
            'status' => 'in_consultation',
            'appointment_id' => $appointment->id,
        ];

        $this->actingAs($actor)
            ->get(route('clinic.records.create', ['appointment' => $appointment->id, ...$filters]))
            ->assertSee('Save dental record')
            ->assertSee("data-confirm=\"Save this dental record to the patient's clinical history?\"", false);

        $this->post(route('clinic.records.store', ['appointment' => $appointment->id, ...$filters]), [
            'diagnosis' => 'Routine examination',
            'treatment' => 'Dental cleaning',
            'treating_dentist_id' => $treatingDentist->id,
            'prescription' => 'Use fluoride rinse',
            'follow_up_date' => $followUpDate,
        ])
            ->assertRedirect(route('clinic.appointment-records', $listFilters).'#appointment-'.$appointment->id)
            ->assertSessionHas('status', 'Dental record saved.');

        $this->assertDatabaseHas('dental_records', [
            'appointment_id' => $appointment->id,
            'patient_id' => $patient->id,
            'diagnosis' => 'Routine examination',
            'treating_dentist_id' => $treatingDentist->id,
            'follow_up_date' => $followUpDate.' 00:00:00',
        ]);
        $this->assertDatabaseCount('bills', 0);

        $this->get(route('clinic.appointment-records', $listFilters))
            ->assertSee('id="appointment-'.$appointment->id.'"', false)
            ->assertSee('bg-amber-50')
            ->assertSee('Follow-up appointments')
            ->assertSee('data-label="Follow-up date"', false)
            ->assertSee('Nov 17, 2026')
            ->assertDontSee('Nov 17, 2026 12:00 AM')
            ->assertSee('Create bill')
            ->assertDontSee('id="appointment-'.$otherAppointment->id.'"', false);

        $this->get(route('clinic.records.create', ['appointment' => $appointment->id, ...$filters]))
            ->assertRedirect(route('clinic.appointment-records', $listFilters).'#appointment-'.$appointment->id)
            ->assertSessionHas('status', 'A dental record already exists for this appointment.');

        $this->assertDatabaseCount('dental_records', 1);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_doctors_can_create_dental_records_from_appointment_records_and_set_a_follow_up_date(): void
    {
        $this->travelTo(Carbon::parse('2026-11-03 08:00:00', config('clinic.timezone')));
        $branch = Branch::factory()->create(['name' => 'Doctor Follow-up Branch']);
        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $branch->id,
        ]);
        $patient = $this->createPatient('P-2026-00150', 'Doctor Follow-up Patient');
        $service = Service::factory()->create(['name' => 'Doctor Follow-up Cleaning']);
        $appointment = Appointment::factory()
            ->for($patient)
            ->for($branch)
            ->for($service)
            ->create([
                'starts_at' => Carbon::parse('2026-11-03 10:00:00', config('clinic.timezone')),
                'status' => 'in_consultation',
            ]);
        QueueEntry::factory()->for($appointment)->create([
            'queue_date' => today(config('clinic.timezone')),
            'status' => 'in_consultation',
        ]);
        $otherBranchAppointment = Appointment::factory()
            ->for($patient)
            ->for(Branch::factory()->create())
            ->create([
                'starts_at' => Carbon::parse('2026-11-03 11:00:00', config('clinic.timezone')),
                'status' => 'in_consultation',
            ]);

        $this->actingAs($doctor)
            ->get(route('clinic.queue.index'))
            ->assertSee($patient->user->name)
            ->assertDontSee(route('clinic.records.create', $appointment));

        $this->get(route('clinic.appointment-records'))
            ->assertSee($patient->user->name)
            ->assertSee(route('clinic.records.create', $appointment));

        $this->get(route('clinic.records.create', $otherBranchAppointment))
            ->assertNotFound();

        $this->get(route('clinic.records.create', $appointment))
            ->assertSee('Save dental record')
            ->assertSee('Treating dentist')
            ->assertSee('aria-label="Treating dentist" disabled', false)
            ->assertSee('>'.$doctor->name.'</option>', false)
            ->assertDontSee('name="treating_dentist_id"', false)
            ->assertSee('Follow-up date')
            ->assertSee('data-follow-up-time-picker', false)
            ->assertSee('data-follow-up-time-trigger', false)
            ->assertSee('data-availability-url="'.route('clinic.follow-up-times').'"', false)
            ->assertSee('data-branch-id="'.$branch->id.'"', false)
            ->assertSee('data-exclude-appointment-id="'.$appointment->id.'"', false)
            ->assertSee('name="follow_up_time"', false);

        $otherDentist = User::factory()->create([
            'name' => 'Another Branch Dentist',
            'role' => 'doctor',
            'branch_id' => $branch->id,
        ]);
        $this->post(route('clinic.records.store', $appointment), [
            'diagnosis' => 'Follow-up diagnosis',
            'treatment' => 'Follow-up treatment',
            'treating_dentist_id' => $otherDentist->id,
            'follow_up_date' => '2026-11-17',
            'follow_up_time' => '14:00',
        ])
            ->assertRedirect(route('clinic.appointment-records', [
                'date' => $appointment->starts_at->toDateString(),
                'status' => 'in_consultation',
                'appointment_id' => $appointment->id,
            ]).'#appointment-'.$appointment->id)
            ->assertSessionHas('status', 'Dental record saved.');

        $this->assertDatabaseHas('dental_records', [
            'appointment_id' => $appointment->id,
            'created_by' => $doctor->id,
            'treating_dentist_id' => $doctor->id,
            'follow_up_date' => '2026-11-17 00:00:00',
        ]);
        $this->assertSame('2:00 PM', $appointment->fresh()->dentalRecord->formattedFollowUpTime());

        $this->get(route('clinic.appointment-records', [
            'date' => $appointment->starts_at->toDateString(),
            'status' => 'in_consultation',
            'appointment_id' => $appointment->id,
        ]))
            ->assertSee(route('clinic.bills.create', $appointment));

        $this->get(route('clinic.bills.create', $appointment))
            ->assertSee('Create bill');

        $this->actingAs(User::factory()->create(['role' => 'staff']))
            ->get(route('clinic.appointment-records'))
            ->assertSee('Follow-up appointments')
            ->assertSee('Nov 17, 2026')
            ->assertSee('2:00 PM')
            ->assertDontSee('Nov 17, 2026 12:00 AM')
            ->assertSee($patient->user->name);
    }

    public function test_invalid_dental_record_submission_returns_to_the_form_without_creating_a_record(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00063');
        $appointment = Appointment::factory()->for($patient)->create([
            'status' => 'in_consultation',
        ]);
        $formUrl = route('clinic.records.create', $appointment);

        $this->from($formUrl)
            ->actingAs($staff)
            ->post(route('clinic.records.store', $appointment), [
                'diagnosis' => '',
                'treatment' => '',
            ])
            ->assertRedirect($formUrl)
            ->assertSessionHasErrors(['diagnosis', 'treatment']);

        $this->assertDatabaseCount('dental_records', 0);
    }

    public function test_dental_record_rejects_follow_up_times_outside_the_clinic_schedule(): void
    {
        $this->travelTo(Carbon::parse('2026-11-03 08:00:00', config('clinic.timezone')));
        $branch = Branch::factory()->create();
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $branch->id,
        ]);
        $patient = $this->createPatient('P-2026-00310');
        $appointment = Appointment::factory()
            ->for($patient)
            ->for($branch)
            ->create([
                'status' => 'in_consultation',
            ]);
        $dentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($staff)
            ->from(route('clinic.records.create', $appointment))
            ->post(route('clinic.records.store', $appointment), [
                'treating_dentist_id' => $dentist->id,
                'diagnosis' => 'Routine review',
                'treatment' => 'Follow-up examination',
                'follow_up_date' => '2026-11-17',
                'follow_up_time' => '12:00',
            ])
            ->assertSessionHasErrors([
                'follow_up_time' => 'Choose an available follow-up time for the selected date.',
            ]);

        $this->assertDatabaseCount('dental_records', 0);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_follow_up_time_requires_a_follow_up_date(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $dentist = User::factory()->create(['role' => 'doctor']);
        $appointment = Appointment::factory()->create([
            'branch_id' => null,
            'status' => 'in_consultation',
        ]);

        $this->actingAs($staff)
            ->from(route('clinic.records.create', $appointment))
            ->post(route('clinic.records.store', $appointment), [
                'treating_dentist_id' => $dentist->id,
                'diagnosis' => 'Routine review',
                'treatment' => 'Follow-up examination',
                'follow_up_time' => '14:30',
            ])
            ->assertRedirect(route('clinic.records.create', $appointment))
            ->assertSessionHasErrors([
                'follow_up_date' => 'The follow up date field is required when follow up time is present.',
            ]);

        $this->assertDatabaseCount('dental_records', 0);
    }

    public function test_patient_cannot_remove_a_patient_account(): void
    {
        $patientUser = User::factory()->create(['role' => 'patient']);
        $patient = $this->createPatient('P-2026-00031');

        $this->actingAs($patientUser)
            ->delete(route('clinic.patients.destroy', $patient), [
                'confirmation' => $patient->patient_number,
            ])
            ->assertForbidden();

        $this->assertTrue($patient->user->fresh()->is_active);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_access_removed']);
    }

    public function test_patient_access_removal_requires_exact_patient_number_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = $this->createPatient('P-2026-00032');
        $originalEmail = $patient->user->email;

        $this->actingAs($admin)
            ->delete(route('clinic.patients.destroy', $patient), [
                'confirmation' => 'P-2026-99999',
            ])
            ->assertSessionHasErrors([
                'confirmation' => 'Enter the patient number exactly to confirm account removal.',
            ]);

        $this->assertTrue($patient->user->fresh()->is_active);
        $this->assertSame($originalEmail, $patient->user->fresh()->email);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_access_removed']);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_see_patient_access_removal_form(string $role): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00033');

        $this->actingAs($actor)
            ->get(route('clinic.patients.show', $patient))
            ->assertSee('Remove patient access')
            ->assertSee('to confirm')
            ->assertSee($patient->patient_number);
    }

    public function test_staff_cannot_create_staff_accounts(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)
            ->get(route('admin.staff.index'))
            ->assertForbidden();
    }

    public function test_admin_can_reset_a_patient_password_and_the_reset_is_audited(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = $this->createPatient('P-2026-00015');
        $patientUser = $patient->user;

        $response = $this->actingAs($admin)
            ->get(route('clinic.patients.show', $patient))
            ->assertOk()
            ->assertSee('Reset patient password');
        $this->assertSame(2, substr_count($response->getContent(), 'data-password-toggle'));

        $response = $this->actingAs($admin)->put(route('clinic.patients.password', $patient), [
            'password' => 'New-secure-password-456!',
            'password_confirmation' => 'New-secure-password-456!',
        ]);

        $response->assertRedirectToRoute('clinic.patients.show', $patient);
        $this->assertTrue(Hash::check('New-secure-password-456!', $patientUser->fresh()->password));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'patient_password_reset',
            'module' => 'patients',
            'record_type' => 'Patient',
            'record_id' => $patient->id,
        ]);
    }

    public function test_guest_cannot_reset_a_patient_password(): void
    {
        $patient = $this->createPatient('P-2026-00019');
        $originalPassword = $patient->user->password;

        $this->put(route('clinic.patients.password', $patient), [
            'password' => 'New-secure-password-456!',
            'password_confirmation' => 'New-secure-password-456!',
        ])->assertRedirectToRoute('login');

        $this->assertSame($originalPassword, $patient->user->fresh()->password);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_password_reset']);
    }

    #[DataProvider('nonAdminRoles')]
    public function test_non_admin_cannot_reset_a_patient_password(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00016');

        $this->actingAs($user)
            ->put(route('clinic.patients.password', $patient), [
                'password' => 'New-secure-password-456!',
                'password_confirmation' => 'New-secure-password-456!',
            ])
            ->assertForbidden();
    }

    public static function nonAdminRoles(): array
    {
        return [
            'staff' => ['staff'],
            'patient' => ['patient'],
            'doctor' => ['doctor'],
        ];
    }

    public function test_patient_password_reset_requires_matching_password_confirmation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = $this->createPatient('P-2026-00017');
        $originalPassword = $patient->user->password;

        $this->actingAs($admin)
            ->put(route('clinic.patients.password', $patient), [
                'password' => 'New-secure-password-456!',
                'password_confirmation' => 'Different-secure-password-789!',
            ])
            ->assertSessionHasErrors('password');

        $this->assertSame($originalPassword, $patient->user->fresh()->password);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'patient_password_reset']);
    }

    public function test_patient_password_reset_form_is_only_shown_to_admins(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);
        $doctor = User::factory()->create(['role' => 'doctor']);
        $patient = $this->createPatient('P-2026-00018');

        $this->actingAs($admin)
            ->get(route('clinic.patients.show', $patient))
            ->assertSee('Reset patient password');
        $this->actingAs($staff)
            ->get(route('clinic.patients.show', $patient))
            ->assertDontSee('Reset patient password');
        $this->actingAs($doctor)
            ->get(route('clinic.patients.show', $patient))
            ->assertDontSee('Reset patient password')
            ->assertDontSee('Remove patient access');
    }

    public function test_rfid_uid_cannot_be_assigned_to_two_patients(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patientOne = $this->createPatient('P-2026-00007');
        $patientTwo = $this->createPatient('P-2026-00008');

        $this->actingAs($staff)
            ->post(route('clinic.rfid.assign', $patientOne), ['uid' => '04-a7-b2'])
            ->assertSessionHasNoErrors();
        $this->post(route('clinic.rfid.assign', $patientTwo), ['uid' => '04-A7-B2'])
            ->assertSessionHasErrors('uid');

        $this->assertSame(1, RfidCard::count());
    }

    public function test_disabled_accounts_cannot_sign_in(): void
    {
        User::factory()->create([
            'email' => 'disabled@example.test',
            'password' => 'Correct-horse-battery-staple!',
            'is_active' => false,
        ]);

        $this->post(route('login.store'), [
            'email' => 'disabled@example.test',
            'password' => 'Correct-horse-battery-staple!',
        ])->assertSessionHasErrors('email');
    }

    public function test_public_appointment_booking_uses_the_authenticated_patient_profile(): void
    {
        Storage::fake('local');
        $patientUser = User::factory()->create(['role' => 'patient']);
        $patient = Patient::create([
            'user_id' => $patientUser->id,
            'patient_number' => 'P-2026-00003',
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Test address',
        ]);
        $otherUser = User::factory()->create(['role' => 'patient']);
        $otherPatient = Patient::create([
            'user_id' => $otherUser->id,
            'patient_number' => 'P-2026-00004',
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Other address',
        ]);
        $service = Service::create(['name' => 'Consultation', 'price' => 500, 'is_active' => true]);
        $bookingStart = now()->next(UnitValue::MONDAY)->setTime(10, 0);

        $this->actingAs($patientUser)
            ->post(route('appointments.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'patient_id' => $otherPatient->id,
                'service_id' => $service->id,
                'appointment_date' => $bookingStart->format('Y-m-d'),
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index');

        $appointment = Appointment::firstOrFail();
        $this->assertSame($patient->id, $appointment->patient_id);
        $this->assertSame('pending', $appointment->status);
        $this->assertSame('00:00:00', $appointment->starts_at->format('H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);

        $this->post(route('appointments.transition', [$appointment, 'cancel']))
            ->assertSessionHasNoErrors();

        $otherAppointment = Appointment::create([
            'patient_id' => $otherPatient->id,
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => now()->addDays(3),
            'status' => 'pending',
        ]);

        $this->post(route('appointments.transition', [$otherAppointment, 'cancel']))
            ->assertNotFound();
    }

    public function test_reference_treatment_catalog_is_seeded_once_without_overwriting_legacy_prices(): void
    {
        $legacyService = Service::create([
            'name' => 'Dental Cleaning',
            'price' => 1000,
            'is_active' => true,
        ]);

        $this->seed();
        $seededServiceCount = Service::count();
        $this->seed();

        $this->assertSame($seededServiceCount, Service::count());
        $this->assertSame('1000.00', $legacyService->fresh()->price);
        $this->assertFalse($legacyService->fresh()->is_active);
        $this->assertDatabaseHas('services', [
            'name' => 'Odontectomy',
            'category' => 'Extraction and Surgical Procedures',
            'price' => '0.00',
            'price_display' => '₱10,000 and up',
            'requires_price_confirmation' => true,
        ]);
        $this->assertDatabaseHas('services', [
            'name' => 'Direct Composite Veneers',
            'price_display' => '₱6,000',
            'requires_price_confirmation' => true,
        ]);
    }

    public function test_patient_and_staff_appointment_forms_render_a_grouped_reference_fee_dropdown(): void
    {
        $this->seed();
        $service = Service::query()->where('name', 'Periapical X-Ray')->firstOrFail();
        $patient = $this->createPatient('P-2026-00040');
        $staff = User::factory()->create(['role' => 'staff']);

        foreach ([$patient->user, $staff] as $user) {
            $response = $this->actingAs($user)
                ->get(route('appointments.index'))
                ->assertSee('data-service-category', false)
                ->assertSee('aria-label="Consultation and Basic Services"', false)
                ->assertSee('aria-label="Oral Prophylaxis and Preventive Treatments"', false)
                ->assertSee('aria-label="Restorative Treatments and Fillings"', false)
                ->assertSee('aria-label="Extraction and Surgical Procedures"', false)
                ->assertSee('aria-label="Crowns, Bridges, and Dental Implants"', false)
                ->assertSee('aria-label="Complete Dentures"', false)
                ->assertSee('aria-label="Partial Dentures"', false)
                ->assertSee('aria-label="Denture Repairs and Other Treatments"', false)
                ->assertSee('name="service_id" required', false)
                ->assertSee('Direct Composite — ₱6,000')
                ->assertSee('Complete Denture — ₱45,000 and up')
                ->assertSee('Natura Tone (U/L) — ₱18,000 and up')
                ->assertSee('Periapical X-Ray — ₱600–₱800')
                ->assertDontSee('SELECTED TREATMENT')
                ->assertDontSee('data-service-selection', false)
                ->assertSee('staff must confirm the final amount before billing');

            $response->assertSee(
                $user->role === 'patient'
                    ? 'data-schedule-confirm="Submit this appointment date for front-desk approval?"'
                    : 'data-schedule-confirm="Register this walk-in appointment and add it to the queue?"',
                false,
            );
            $this->assertSame(1, substr_count($response->getContent(), 'name="service_id" required'));
        }

        $this->assertSame(1, Service::query()->where('name', 'Periapical X-Ray')->count());
        $this->assertDatabaseHas('services', ['id' => $service->id, 'is_active' => true]);
        $this->assertDatabaseHas('services', ['name' => 'Direct Composite', 'category' => 'Restorative Treatments and Fillings']);
        $this->assertDatabaseHas('services', ['name' => 'Direct Composite Veneers', 'category' => 'Veneers']);
        $this->assertDatabaseHas('services', ['name' => 'Recementation of Crown (Per Unit)', 'category' => 'Crowns, Bridges, and Dental Implants']);
    }

    public function test_multiple_patient_requests_can_share_a_date_until_staff_approves_them(): void
    {
        $this->travelTo('2026-10-04 08:00:00');
        Storage::fake('local');

        $firstPatient = $this->createPatient('P-2026-00020');
        $secondPatient = $this->createPatient('P-2026-00021');
        $service = Service::create(['name' => 'Date-only booking test', 'price' => 500, 'is_active' => true]);
        $booking = [
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'appointment_date' => '2026-10-05',
        ];

        $this->actingAs($firstPatient->user)
            ->post(route('appointments.store'), [
                ...$booking,
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('first-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index');
        $firstAppointment = Appointment::query()->where('patient_id', $firstPatient->id)->firstOrFail();
        $this->actingAs($secondPatient->user)
            ->post(route('appointments.store'), [
                ...$booking,
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('second-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index')
            ->assertSessionHasNoErrors();

        $secondAppointment = Appointment::query()->where('patient_id', $secondPatient->id)->firstOrFail();
        $this->assertSame('2026-10-05 00:00:00', $firstAppointment->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-05 00:00:00', $secondAppointment->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);

        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $this->actingAs($staff)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'appointment_date' => '2026-10-05',
                'daily_limit' => 1,
            ])
            ->assertRedirect(route('clinic.appointment-records', [
                'branch_id' => $this->generalTriasBranchId(),
                'date' => '2026-10-05',
            ]));

        $this->actingAs($staff)
            ->post(route('appointments.transition', [$firstAppointment, 'approve']))
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $firstAppointment->fresh()->status);
        $this->assertSame('pending', $secondAppointment->fresh()->status);
        $this->post(route('appointments.transition', [$secondAppointment, 'approve']))
            ->assertSessionHasErrors([
                'status' => 'The daily appointment approval limit has been reached for this branch and date.',
            ]);
        $this->assertSame('pending', $secondAppointment->fresh()->status);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_daily_capacity_cannot_exceed_ten_appointments(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $admin = User::factory()->create(['role' => 'admin']);
        $branchId = $this->generalTriasBranchId();

        $this->actingAs($admin)
            ->get(route('clinic.appointment-records', [
                'branch_id' => $branchId,
                'date' => '2026-10-05',
            ]))
            ->assertSee('max="10"', false);

        $this->post(route('clinic.appointment-capacities.store'), [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 11,
        ])
            ->assertSessionHasErrors('daily_limit');

        $this->assertDatabaseMissing('appointment_day_capacities', [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-05',
        ]);
    }

    public function test_daily_capacity_is_required_and_cancellation_releases_an_approval_spot(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $branchId = $this->generalTriasBranchId();
        $firstPatient = $this->createPatient('P-2026-CAP001');
        $secondPatient = $this->createPatient('P-2026-CAP002');
        $service = Service::create(['name' => 'Daily capacity test', 'price' => 500, 'is_active' => true]);
        $firstAppointment = Appointment::factory()->for($firstPatient)->for($service)->create([
            'branch_id' => $branchId,
            'type' => 'online',
            'starts_at' => '2026-10-05 00:00:00',
            'status' => 'pending',
        ]);
        $secondAppointment = Appointment::factory()->for($secondPatient)->for($service)->create([
            'branch_id' => $branchId,
            'type' => 'online',
            'starts_at' => '2026-10-05 00:00:00',
            'status' => 'pending',
        ]);
        $staff = User::factory()->create(['role' => 'staff', 'branch_id' => $branchId]);

        $this->actingAs($staff)
            ->post(route('appointments.transition', [$firstAppointment, 'approve']))
            ->assertSessionHasErrors([
                'status' => 'Set a daily appointment limit for this branch and date before approving requests.',
            ]);
        $this->assertSame('pending', $firstAppointment->fresh()->status);
        $this->get(route('clinic.appointment-records'))
            ->assertSee('Go to matching filter')
            ->assertSee('branch_id='.$branchId.'&amp;date=2026-10-05', false);

        $this->get(route('clinic.appointment-records', [
            'branch_id' => $branchId,
            'date' => '2026-10-05',
        ]))
            ->assertSee('Set daily limit first')
            ->assertDontSee('Go to matching filter');

        $this->post(route('clinic.appointment-capacities.store'), [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 1,
        ])->assertRedirect(route('clinic.appointment-records', [
            'branch_id' => $branchId,
            'date' => '2026-10-05',
        ]));
        $this->get(route('clinic.appointment-records', [
            'branch_id' => $branchId,
            'date' => '2026-10-05',
        ]))
            ->assertSee('Daily approval limit')
            ->assertSee('spot(s) remaining')
            ->assertSee('pending request(s)')
            ->assertSee('name="daily_limit"', false);
        $this->assertDatabaseHas('appointment_day_capacities', [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $staff->id,
            'action' => 'appointment_capacity_updated',
        ]);

        $this->post(route('appointments.transition', [$firstAppointment, 'approve']))
            ->assertSessionHasNoErrors();
        $this->post(route('appointments.transition', [$secondAppointment, 'approve']))
            ->assertSessionHasErrors('status');
        $this->assertSame('approved', $firstAppointment->fresh()->status);
        $this->assertSame('pending', $secondAppointment->fresh()->status);
        $this->get(route('clinic.appointment-records', [
            'branch_id' => $branchId,
            'date' => '2026-10-05',
        ]))
            ->assertSee('type="button" disabled>Fully booked</button>', false)
            ->assertDontSee('data-confirm="Approve this appointment for the selected date?"', false);

        $this->actingAs($firstPatient->user)
            ->post(route('appointments.transition', [$firstAppointment, 'cancel']))
            ->assertSessionHasNoErrors();
        $this->actingAs($staff)
            ->post(route('appointments.transition', [$secondAppointment, 'approve']))
            ->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $firstAppointment->fresh()->status);
        $this->assertSame('approved', $secondAppointment->fresh()->status);
    }

    public function test_daily_limits_are_scoped_by_branch_and_date_and_cannot_be_lowered_below_usage(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $generalTriasId = $this->generalTriasBranchId();
        $dasmarinasId = (int) Branch::query()->where('slug', 'dasmarinas')->value('id');
        $patient = $this->createPatient('P-2026-CAP003');
        $service = Service::create(['name' => 'Branch capacity scope test', 'price' => 500, 'is_active' => true]);
        $appointments = collect([
            [$generalTriasId, '2026-10-05'],
            [$dasmarinasId, '2026-10-05'],
            [$generalTriasId, '2026-10-06'],
        ])->map(fn (array $schedule): Appointment => Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $schedule[0],
            'type' => 'online',
            'starts_at' => $schedule[1].' 00:00:00',
            'status' => 'pending',
        ]));
        $admin = User::factory()->create(['role' => 'admin']);

        foreach ([
            [$generalTriasId, '2026-10-05'],
            [$dasmarinasId, '2026-10-05'],
            [$generalTriasId, '2026-10-06'],
        ] as [$branchId, $date]) {
            $this->actingAs($admin)
                ->post(route('clinic.appointment-capacities.store'), [
                    'branch_id' => $branchId,
                    'appointment_date' => $date,
                    'daily_limit' => 1,
                ])
                ->assertRedirect();
        }

        foreach ($appointments as $appointment) {
            $this->post(route('appointments.transition', [$appointment, 'approve']))
                ->assertSessionHasNoErrors();
        }

        $this->post(route('clinic.appointment-capacities.store'), [
            'branch_id' => $generalTriasId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 0,
        ])->assertSessionHasErrors([
            'daily_limit' => 'The daily limit cannot be lower than the 1 appointment(s) already counted for this date.',
        ]);

        $this->assertDatabaseHas('appointment_day_capacities', [
            'branch_id' => $generalTriasId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 1,
        ]);
    }

    public function test_daily_capacity_management_rejects_doctors_and_staff_from_other_branches(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $generalTriasId = $this->generalTriasBranchId();
        $dasmarinasId = (int) Branch::query()->where('slug', 'dasmarinas')->value('id');
        $staff = User::factory()->create(['role' => 'staff', 'branch_id' => $generalTriasId]);
        $doctor = User::factory()->create(['role' => 'doctor', 'branch_id' => $generalTriasId]);
        $capacity = [
            'branch_id' => $dasmarinasId,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 5,
        ];

        $this->actingAs($staff)
            ->post(route('clinic.appointment-capacities.store'), $capacity)
            ->assertNotFound();
        $this->actingAs($doctor)
            ->post(route('clinic.appointment-capacities.store'), $capacity)
            ->assertForbidden();

        $this->assertDatabaseCount('appointment_day_capacities', 0);
    }

    public function test_approved_appointments_cannot_be_rescheduled_beyond_the_new_date_capacity(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $branchId = $this->generalTriasBranchId();
        $patient = $this->createPatient('P-2026-CAP004');
        $otherPatient = $this->createPatient('P-2026-CAP005');
        $secondOtherPatient = $this->createPatient('P-2026-CAP006');
        $service = Service::create(['name' => 'Approved reschedule capacity test', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $branchId,
            'type' => 'online',
            'starts_at' => '2026-10-05 00:00:00',
            'status' => 'approved',
        ]);
        Appointment::factory()->for($otherPatient)->for($service)->create([
            'branch_id' => $branchId,
            'type' => 'online',
            'starts_at' => '2026-10-06 00:00:00',
            'status' => 'approved',
        ]);
        Appointment::factory()->for($secondOtherPatient)->for($service)->create([
            'branch_id' => $branchId,
            'type' => 'appointment',
            'starts_at' => '2026-10-06 00:00:00',
            'status' => 'approved',
        ]);
        $staff = User::factory()->create(['role' => 'staff', 'branch_id' => $branchId]);

        $this->actingAs($staff)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $branchId,
                'appointment_date' => '2026-10-06',
                'daily_limit' => 1,
            ])
            ->assertSessionHasErrors('daily_limit');
        $this->assertDatabaseMissing('appointment_day_capacities', [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-06',
        ]);

        $this->post(route('clinic.appointment-capacities.store'), [
            'branch_id' => $branchId,
            'appointment_date' => '2026-10-06',
            'daily_limit' => 2,
        ])->assertRedirect();

        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'appointment_date' => '2026-10-06',
        ])->assertSessionHasErrors('appointment_date');

        $this->assertSame('2026-10-05 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_availability_endpoint_reports_open_dates_independently_of_bookings_and_slots(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $patient = $this->createPatient('P-2026-00022');
        $branchId = $this->generalTriasBranchId();
        $service = Service::create([
            'name' => 'Availability endpoint test',
            'price' => 500,
            'duration_minutes' => 10,
            'is_active' => true,
        ]);
        Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-05 10:00:00',
            'duration_minutes' => 10,
            'status' => 'pending',
        ]);
        DB::table('appointment_slots')->insert([
            'branch_id' => $branchId,
            'starts_at' => '2026-10-05 10:00:00',
            'appointment_id' => null,
        ]);
        $staff = User::factory()->create(['role' => 'staff', 'branch_id' => $branchId]);
        $this->actingAs($staff)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $branchId,
                'appointment_date' => '2026-10-06',
                'daily_limit' => 1,
            ])
            ->assertRedirect();
        $fullDateAppointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $branchId,
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-06 00:00:00',
            'duration_minutes' => 10,
            'status' => 'approved',
        ]);

        $response = $this->actingAs($patient->user)
            ->getJson(route('appointments.availability', [
                'month' => '2026-10',
                'branch_id' => $branchId,
            ]));

        $response->assertOk();
        $response->assertJsonPath('days.2026-10-05', true);
        $response->assertJsonPath('days.2026-10-06', false);
        $response->assertJsonPath('full_dates.2026-10-06', true);
        $response->assertJsonPath('days.2026-10-10', true);
        $response->assertJsonPath('days.2026-10-03', false);
        $response->assertJsonPath('days.2026-10-11', false);

        $this->actingAs($patient->user)
            ->post(route('appointments.store'), [
                'branch_id' => $branchId,
                'service_id' => $service->id,
                'appointment_date' => '2026-10-06',
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('receipt.png'),
            ])
            ->assertSessionHasErrors('appointment_date');

        foreach (['staff', 'admin'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $roleResponse = $this->actingAs($user)
                ->getJson(route('appointments.availability', [
                    'month' => '2026-10',
                    'branch_id' => $branchId,
                ]));

            $roleResponse->assertOk()->assertJsonPath('month', '2026-10');
            $roleResponse->assertJsonPath('days.2026-10-05', true);
            $roleResponse->assertJsonPath('days.2026-10-06', false);
            $roleResponse->assertJsonPath('full_dates.2026-10-06', true);
        }

        $rescheduleAvailability = $this->actingAs($staff)
            ->getJson(route('appointments.availability', [
                'month' => '2026-10',
                'branch_id' => $branchId,
                'exclude_appointment_id' => $fullDateAppointment->id,
            ]));
        $rescheduleAvailability->assertOk()
            ->assertJsonPath('days.2026-10-06', true);

        $this->actingAs($patient->user)->get(route('appointments.index'))
            ->assertSee('data-availability-calendar', false)
            ->assertDontSee('name="appointment_time"', false)
            ->assertSee('Available date')
            ->assertSee('Unavailable')
            ->assertSee('Fully booked');
    }

    public function test_nationwide_philippine_holidays_are_unavailable_and_cannot_be_booked(): void
    {
        $this->travelTo('2026-11-04 08:00:00');
        $patient = $this->createPatient('P-2026-00250');
        $service = Service::factory()->create(['duration_minutes' => 30]);
        $branchId = $this->generalTriasBranchId();

        $decemberAvailability = $this->actingAs($patient->user)
            ->getJson(route('appointments.availability', [
                'month' => '2026-12',
                'branch_id' => $branchId,
                'service_id' => $service->id,
            ]));

        $decemberAvailability->assertOk()
            ->assertJsonPath('holidays.2026-12-08', 'Feast of the Immaculate Conception')
            ->assertJsonPath('days.2026-12-08', false)
            ->assertJsonPath('days.2026-12-09', true);

        $march2027Availability = $this->getJson(route('appointments.availability', [
            'month' => '2027-03',
            'branch_id' => $branchId,
            'service_id' => $service->id,
        ]));

        $march2027Availability->assertOk()
            ->assertJsonPath('holidays.2027-03-25', 'Maundy Thursday')
            ->assertJsonPath('days.2027-03-25', false);

        $this->get(route('appointments.index'))
            ->assertSee('calendar-day-holiday', false)
            ->assertSee('>Holiday</span>', false);

        foreach ([
            ['2026-02', '2026-02-17', 'Chinese New Year'],
            ['2026-03', '2026-03-20', "Eid'l Fitr"],
            ['2026-05', '2026-05-27', "Eid'l Adha"],
            ['2027-02', '2027-02-06', 'Chinese New Year'],
        ] as [$month, $holidayDate, $holidayName]) {
            $availability = $this->getJson(route('appointments.availability', [
                'month' => $month,
                'branch_id' => $branchId,
                'service_id' => $service->id,
            ]));

            $availability->assertOk()
                ->assertJsonPath("holidays.{$holidayDate}", $holidayName)
                ->assertJsonPath("days.{$holidayDate}", false);
        }

        $this->post(route('appointments.store'), [
            'branch_id' => $branchId,
            'service_id' => $service->id,
            'appointment_date' => '2026-12-08',
            'payment_method' => 'gcash',
            'payment_proof' => UploadedFile::fake()->image('receipt.png'),
        ])->assertSessionHasErrors([
            'appointment_date' => 'Appointments cannot be booked on Feast of the Immaculate Conception. Please select another date.',
        ]);

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_cancelling_a_date_request_does_not_leave_a_reserved_slot(): void
    {
        $this->travelTo('2026-10-04 08:00:00');
        Storage::fake('local');

        $firstPatient = $this->createPatient('P-2026-00023');
        $secondPatient = $this->createPatient('P-2026-00024');
        $service = Service::create(['name' => 'Cancelled date request test', 'price' => 500, 'is_active' => true]);
        $booking = [
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'appointment_date' => '2026-10-05',
        ];

        $this->actingAs($firstPatient->user)
            ->post(route('appointments.store'), [
                ...$booking,
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('first-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index');
        $appointment = Appointment::firstOrFail();
        $this->get(route('appointments.index'))
            ->assertSee('data-confirm="Cancel this appointment request?"', false)
            ->assertSee('<button class="btn-danger">Cancel</button>', false);

        $this->post(route('appointments.transition', [$appointment, 'cancel']))
            ->assertSessionHasNoErrors();

        $this->actingAs($secondPatient->user)
            ->post(route('appointments.store'), [
                ...$booking,
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('second-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index')
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_staff_is_prompted_before_rejecting_an_appointment(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00251');
        Appointment::factory()->for($patient)->create(['status' => 'pending']);

        $this->actingAs($staff)
            ->get(route('clinic.appointment-records'))
            ->assertSee('data-confirm="Reject this appointment request? The patient will be notified."', false)
            ->assertSee('<button class="btn-danger">Reject</button>', false);
    }

    public function test_staff_rescheduling_changes_only_the_appointment_date(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00025');
        $service = Service::create(['name' => 'Rescheduled date test', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-05 10:00:00',
            'status' => 'pending',
        ]);

        $availability = $this->actingAs($staff)
            ->getJson(route('appointments.availability', [
                'month' => '2026-10',
                'branch_id' => $this->generalTriasBranchId(),
            ]));
        $availability->assertOk()->assertJsonPath('days.2026-10-05', true);

        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'appointment_date' => '2026-10-06',
        ])->assertRedirect();

        $this->assertSame('2026-10-06 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_reschedule_appointments_to_a_different_date(string $role): void
    {
        $this->travelTo('2026-10-09 16:30:00');

        $user = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00041');
        $service = Service::create([
            'name' => 'Date-only reschedule test',
            'price' => 500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-10 15:10:00',
            'duration_minutes' => 30,
            'status' => 'pending',
        ]);
        $this->actingAs($user)
            ->get(route('clinic.appointment-records'))
            ->assertSee('Reschedule')
            ->assertSee('name="appointment_date"', false)
            ->assertDontSee('name="appointment_time"', false);

        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'appointment_date' => '2026-10-12',
        ])->assertRedirect();

        $this->assertSame('2026-10-12 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'appointment_rescheduled',
            'record_id' => (string) $appointment->id,
        ]);
    }

    public function test_branch_doctor_can_manage_appointments_and_open_branch_clinic_pages(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $patient = $this->createPatient('P-2026-00040');
        $service = Service::create([
            'name' => 'Doctor reschedule test',
            'price' => 500,
            'duration_minutes' => 30,
            'is_active' => true,
        ]);
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-05 10:00:00',
            'duration_minutes' => 30,
            'status' => 'pending',
        ]);

        $this->actingAs($doctor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Clinic overview')
            ->assertSee('data-dashboard-detail="today_appointments"', false);

        $this->actingAs($doctor)
            ->get(route('appointments.index'))
            ->assertSee($patient->user->name)
            ->assertSee('Reschedule')
            ->assertDontSee('>Approve<', false)
            ->assertDontSee('>Reject<', false);

        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'appointment_date' => '2026-10-06',
        ])->assertRedirect();

        $this->assertSame('2026-10-06 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $doctor->id,
            'action' => 'appointment_rescheduled',
            'record_id' => (string) $appointment->id,
        ]);
        $this->assertDatabaseCount('sms_logs', 0);

        $this->post(route('appointments.transition', [$appointment, 'cancel']))
            ->assertRedirect();
        $this->assertSame('cancelled', $appointment->fresh()->status);
        $this->get(route('clinic.patients.index'))->assertOk();
        $this->get(route('clinic.billing.index'))->assertOk();
    }

    public function test_admin_can_create_and_manage_doctor_accounts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->post(route('admin.staff.store'), [
                'name' => 'Clinic Doctor',
                'email' => 'doctor@example.test',
                'phone' => '09170000000',
                'role' => 'doctor',
                'branch_id' => $this->generalTriasBranchId(),
                'password' => 'Temporary-doctor-password!',
                'password_confirmation' => 'Temporary-doctor-password!',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Doctor account created.');

        $doctor = User::query()->where('email', 'doctor@example.test')->firstOrFail();
        $this->assertSame('doctor', $doctor->role);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'doctor_created',
            'record_id' => (string) $doctor->id,
        ]);

        $this->get(route('admin.staff.index'))
            ->assertSee('Staff and doctor accounts')
            ->assertSee('Clinic Doctor')
            ->assertSee('Doctor')
            ->assertSee('General Trias Branch')
            ->assertSee('<button class="btn-small shrink-0">Save</button>', false)
            ->assertSee('<button class="btn-danger">Disable</button>', false)
            ->assertSee('<button class="btn-small min-h-11">Reset</button>', false);

        $this->patch(route('admin.staff.toggle', $doctor))
            ->assertSessionHas('status', 'Doctor account status updated.');

        $this->assertFalse($doctor->fresh()->is_active);
    }

    public function test_staff_rescheduling_persists_a_date_without_assigning_a_time(): void
    {
        $this->travelTo('2026-10-01 08:00:00');

        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00009');
        $service = Service::create(['name' => 'Checkup', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => now()->addDays(2)->setTime(10, 0),
            'status' => 'approved',
        ]);

        $newDate = now()->addDays(4)->startOfDay();
        $this->actingAs($staff)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'appointment_date' => $newDate->format('Y-m-d'),
                'daily_limit' => 1,
            ])
            ->assertRedirect();
        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'appointment_date' => $newDate->format('Y-m-d'),
        ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Appointment rescheduled to '.$newDate->format('F j, Y').'.');

        $this->assertSame(
            $newDate->format('Y-m-d H:i:s'),
            $appointment->fresh()->starts_at->format('Y-m-d H:i:s'),
        );
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->actingAs($patient->user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($newDate->format('l, F j, Y'))
            ->assertDontSee($newDate->format('l, F j, Y · g:i A'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'appointment_rescheduled',
            'record_id' => (string) $appointment->id,
        ]);
        $this->actingAs($staff)
            ->get(route('clinic.appointment-records'))
            ->assertSee('<details class="min-w-0">', false)
            ->assertSee('<summary class="btn-small cursor-pointer list-none">Reschedule</summary>', false)
            ->assertSee('data-schedule-confirm="Save this new appointment date?"', false)
            ->assertSee('name="appointment_date"', false)
            ->assertDontSee('name="appointment_time"', false)
            ->assertSee('data-exclude-appointment-id="'.$appointment->id.'"', false)
            ->assertSee('data-selected-date-label', false)
            ->assertSee('>Save new date</button>', false);
    }

    public function test_rescheduling_allows_multiple_appointments_on_the_same_date(): void
    {
        $this->travelTo('2026-10-01 08:00:00');

        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00010');
        $service = Service::create(['name' => 'Dental Exam', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => now()->addDays(2)->setTime(10, 0),
            'status' => 'pending',
        ]);
        $takenDate = now()->addDays(4)->startOfDay();
        Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => $takenDate->copy()->setTime(15, 30),
            'status' => 'approved',
        ]);

        $this->actingAs($staff)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'appointment_date' => $takenDate->format('Y-m-d'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            $takenDate->format('Y-m-d H:i:s'),
            $appointment->fresh()->starts_at->format('Y-m-d H:i:s'),
        );
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_print_the_billing_page_and_an_individual_bill(string $role): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 12:00:00', config('clinic.timezone')));
        $actor = User::factory()->create(['role' => $role]);
        $bill = Bill::factory()->create([
            'bill_number' => 'B-2026-PRINT01',
            'created_by' => $actor->id,
            'subtotal' => 6500,
            'total' => 6500,
            'payment_status' => 'paid',
        ]);
        $payment = Payment::factory()->for($bill)->create([
            'amount' => 6500,
            'applied_amount' => 6500,
        ]);
        Receipt::factory()->for($payment)->create(['receipt_number' => 'AR-2026-PRINT01']);
        BillItem::factory()->for($bill)->create([
            'service_name' => 'Dental Cleaning',
            'quantity' => 1,
            'unit_price' => 6500,
            'subtotal' => 6500,
        ]);
        $otherBill = Bill::factory()->create(['bill_number' => 'B-2026-PRINT02']);

        $this->actingAs($actor)
            ->get(route('clinic.billing.index'))
            ->assertOk()
            ->assertSee('Filter by date')
            ->assertSee('name="date"', false)
            ->assertSee('value="2026-10-21"', false)
            ->assertSee('🖨 Print Bills for Date')
            ->assertSee('🖨 Print Bill')
            ->assertSee('data-billing-print-report', false)
            ->assertSee('Generated October 21, 2026 12:00 PM')
            ->assertSee('class="billing-print-logo"', false)
            ->assertSee('class="bill-print-logo"', false)
            ->assertSee(asset('images/landing/doc-brigs-logo.png'))
            ->assertSee('billing-print-column-payment', false)
            ->assertSee('Bill Number')
            ->assertSee('Bill Date')
            ->assertSee('Patient Name')
            ->assertSee('Patient ID')
            ->assertSee('Total Amount')
            ->assertSee('Amount Paid')
            ->assertSee('Remaining Balance')
            ->assertSee('Payment Status')
            ->assertSee('AR / Receipt Number')
            ->assertSee('B-2026-PRINT01')
            ->assertSee('B-2026-PRINT02')
            ->assertSee('Bill processed by')
            ->assertSee($actor->name)
            ->assertSee('data-print-bill="bill-print-'.$bill->id.'"', false)
            ->assertSee('data-print-bill="bill-print-'.$otherBill->id.'"', false)
            ->assertSee('id="bill-print-'.$bill->id.'"', false)
            ->assertSee('id="bill-print-'.$otherBill->id.'"', false)
            ->assertSee('ACKNOWLEDGEMENT RECEIPT (AR) ONLY')
            ->assertSee('ACKNOWLEDGEMENT RECEIPT ONLY – This document acknowledges receipt of payment and is not an Official Receipt or a BIR-compliant Sales Invoice.')
            ->assertSee('Payment date & time')
            ->assertSee('Oct 21, 2026 12:00 PM')
            ->assertSee($bill->patient->user->name)
            ->assertSee($bill->patient->patient_number)
            ->assertSee('Dental Cleaning')
            ->assertSee('CASH')
            ->assertSee('AR-2026-PRINT01')
            ->assertSee('₱6,500.00')
            ->assertSee('Doc Brigs Dental Care');
    }

    public function test_billing_date_filter_shows_all_bills_created_on_the_selected_clinic_date(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 12:00:00', config('clinic.timezone')));
        $actor = User::factory()->create(['role' => 'admin']);

        foreach (range(1, 21) as $number) {
            $bill = Bill::factory()->create([
                'bill_number' => sprintf('B-2026-DATE%02d', $number),
            ]);
            DB::table('bills')->where('id', $bill->id)->update([
                'created_at' => '2026-10-02 12:00:00',
            ]);
        }

        $billOnPreviousClinicDate = Bill::factory()->create(['bill_number' => 'B-2026-DATEPREV']);
        DB::table('bills')->where('id', $billOnPreviousClinicDate->id)->update([
            'created_at' => '2026-10-01 15:59:59',
        ]);
        $billAtClinicDateStart = Bill::factory()->create(['bill_number' => 'B-2026-DATESTART']);
        DB::table('bills')->where('id', $billAtClinicDateStart->id)->update([
            'created_at' => '2026-10-01 16:00:00',
        ]);
        $billAtClinicDateEnd = Bill::factory()->create(['bill_number' => 'B-2026-DATEEND']);
        DB::table('bills')->where('id', $billAtClinicDateEnd->id)->update([
            'created_at' => '2026-10-02 15:59:59',
        ]);

        $this->actingAs($actor)
            ->get(route('clinic.billing.index', ['date' => '2026-10-02']))
            ->assertOk()
            ->assertSee('value="2026-10-02"', false)
            ->assertSee('B-2026-DATE01')
            ->assertSee('B-2026-DATE21')
            ->assertSee('B-2026-DATESTART')
            ->assertSee('B-2026-DATEEND')
            ->assertDontSee('B-2026-DATEPREV')
            ->assertDontSee('name="page"', false);
    }

    public function test_billing_date_filter_rejects_an_invalid_date(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);

        $this->actingAs($actor)
            ->get(route('clinic.billing.index', ['date' => 'not-a-date']))
            ->assertSessionHasErrors('date');
    }

    public function test_variable_fee_is_confirmed_by_staff_before_it_is_added_to_a_bill(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00041');
        $service = Service::create([
            'name' => 'Variable Fee Treatment',
            'category' => 'Other Services',
            'price' => 0,
            'price_display' => '₱1,000–₱1,500',
            'requires_price_confirmation' => true,
            'is_active' => true,
        ]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertSee('₱1,000–₱1,500')
            ->assertSee('name="final_price"', false)
            ->assertSee('data-money-input', false)
            ->assertSee('name="confirm_final_price"', false);

        $this->post(route('clinic.bills.store', $appointment), [
            'discount_value' => '0',
        ])->assertSessionHasErrors(['final_price', 'confirm_final_price']);
        $this->assertDatabaseCount('bills', 0);
        $this->assertSame('in_consultation', $appointment->fresh()->status);

        $this->post(route('clinic.bills.store', $appointment), [
            'final_price' => '1200.00',
            'discount_value' => '8.33',
        ])->assertSessionHasErrors('confirm_final_price');
        $this->assertDatabaseCount('bills', 0);

        $this->post(route('clinic.bills.store', $appointment), [
            'final_price' => '1200.00',
            'confirm_final_price' => '1',
            'discount_value' => '100.01',
        ])->assertSessionHasErrors('discount_value');
        $this->assertDatabaseCount('bills', 0);

        $this->post(route('clinic.bills.store', $appointment), [
            'final_price' => '1,200.50',
            'confirm_final_price' => '1',
            'discount_value' => '8.33',
        ])->assertRedirectToRoute('clinic.billing.index');

        $bill = Bill::firstOrFail();
        $this->assertDatabaseHas('bills', [
            'id' => $bill->id,
            'created_by' => $staff->id,
            'subtotal' => '1200.50',
            'discount_type' => 'percentage',
            'discount_value' => '8.33',
            'discount' => '100.00',
            'total' => '1100.50',
        ]);
        $this->assertDatabaseHas('bill_items', [
            'bill_id' => $bill->id,
            'service_id' => $service->id,
            'service_name' => 'Variable Fee Treatment',
            'unit_price' => '1200.50',
            'subtotal' => '1200.50',
        ]);
        $this->assertSame('billed', $appointment->fresh()->status);
    }

    public function test_percentage_discount_calculates_new_bill_amount_and_preserves_existing_fixed_bill(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00121');
        $service = Service::factory()->create([
            'name' => 'Comprehensive Treatment',
            'price' => 12000,
        ]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);
        $historicalBill = Bill::factory()->for($patient)->create([
            'subtotal' => '1000.00',
            'discount' => '125.00',
            'total' => '875.00',
            'payment_status' => 'partially_paid',
        ]);
        $historicalPayment = Payment::factory()->for($historicalBill)->create([
            'amount' => '200.00',
            'applied_amount' => '200.00',
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertOk()
            ->assertSee('Discount (%)')
            ->assertSee('data-discounted-total', false)
            ->assertSee('data-discount-amount', false);

        $this->post(route('clinic.bills.store', $appointment), [
            'discount_value' => '10',
        ])->assertRedirectToRoute('clinic.billing.index');

        $newBill = Bill::query()->where('appointment_id', $appointment->id)->firstOrFail();
        $this->assertDatabaseHas('bills', [
            'id' => $newBill->id,
            'subtotal' => '12000.00',
            'discount_type' => 'percentage',
            'discount_value' => '10.00',
            'discount' => '1200.00',
            'total' => '10800.00',
        ]);
        $this->assertDatabaseHas('bills', [
            'id' => $historicalBill->id,
            'discount_type' => 'fixed',
            'discount_value' => '0.00',
            'discount' => '125.00',
            'total' => '875.00',
            'payment_status' => 'partially_paid',
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $historicalPayment->id,
            'bill_id' => $historicalBill->id,
            'applied_amount' => '200.00',
        ]);

        $newBillPayment = Payment::factory()->for($newBill)->create([
            'amount' => '100.00',
            'applied_amount' => '100.00',
        ]);
        $receipt = Receipt::factory()->for($newBillPayment)->create();

        $this->actingAs($staff)
            ->get(route('clinic.billing.index'))
            ->assertSee('Discount (10%)')
            ->assertSee('Discount: ₱125.00')
            ->assertSee('₱1,200.00');

        $this->actingAs($patient->user)
            ->get(route('patient.billing'))
            ->assertSee('Discount (10%)')
            ->assertSee('₱1,200.00')
            ->assertSee('₱125.00');

        $this->actingAs($staff)
            ->get(route('receipts.show', $receipt))
            ->assertSee('Discount (10%)')
            ->assertSee('₱1,200.00');
    }

    #[DataProvider('cardDiscountTypes')]
    public function test_senior_and_pwd_discounts_require_and_encrypt_the_card_number(
        string $discountType,
        string $cardNumber,
    ): void {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00155');
        $service = Service::factory()->create(['price' => 12000]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);
        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertSee('Senior/PWD Card ID')
            ->assertSee('data-discount-card-number', false)
            ->assertSee('maxlength="20"', false)
            ->assertSee('pattern="\\d{2}-\\d{4,5}-\\d{3}-\\d{6,7}"', false)
            ->assertSee('RR-PPMM-BBB-NNNNNNN')
            ->assertSee('SS-PPMM-BBB-NNNNNN');

        $this->from(route('clinic.bills.create', $appointment))
            ->post(route('clinic.bills.store', $appointment), [
                'discount_type' => $discountType,
            ])
            ->assertRedirect(route('clinic.bills.create', $appointment))
            ->assertSessionHasErrors([
                'discount_card_number' => 'Enter the Senior or PWD card number before applying this discount.',
            ]);

        $this->assertDatabaseCount('bills', 0);

        $this->post(route('clinic.bills.store', $appointment), [
            'discount_type' => $discountType,
            'discount_card_number' => $cardNumber,
        ])->assertRedirectToRoute('clinic.billing.index');

        $bill = Bill::query()->where('appointment_id', $appointment->id)->firstOrFail();
        $this->assertSame($cardNumber, $bill->discount_card_number);
        $this->assertNotSame($cardNumber, $bill->getRawOriginal('discount_card_number'));
        $this->assertArrayNotHasKey('discount_card_number', $bill->toArray());
        $this->assertDatabaseHas('bills', [
            'id' => $bill->id,
            'discount_type' => $discountType,
            'discount_value' => '20.00',
            'discount' => '2400.00',
            'total' => '9600.00',
        ]);
    }

    public static function cardDiscountTypes(): array
    {
        return [
            'senior LGU variation' => ['senior', '01-02030-004-1234567'],
            'senior standard example' => ['senior', '01-0203-004-123456'],
            'PWD standard format' => ['pwd', '01-0203-004-1234567'],
            'PWD LGU variation' => ['pwd', '01-02030-004-1234567'],
        ];
    }

    #[DataProvider('invalidCardDiscountTypes')]
    public function test_senior_and_pwd_card_numbers_must_match_their_format(
        string $discountType,
        string $cardNumber,
        string $errorMessage,
    ): void {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00311');
        $service = Service::factory()->create(['price' => 12000]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->from(route('clinic.bills.create', $appointment))
            ->post(route('clinic.bills.store', $appointment), [
                'discount_type' => $discountType,
                'discount_card_number' => $cardNumber,
            ])
            ->assertSessionHasErrors([
                'discount_card_number' => $errorMessage,
            ]);

        $this->assertDatabaseCount('bills', 0);
    }

    public static function invalidCardDiscountTypes(): array
    {
        return [
            'Senior card with too few serial digits' => [
                'senior',
                '01-0203-004-12345',
                'Enter a valid Senior card ID using the displayed digit groups and hyphens.',
            ],
            'PWD card with too few serial digits' => [
                'pwd',
                '01-0203-004-123456',
                'Enter a valid PWD card ID using the displayed digit groups and hyphens.',
            ],
        ];
    }

    public function test_none_discount_disables_percentage_input_and_creates_bill_without_a_percentage_value(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00152');
        $service = Service::factory()->create(['price' => 12000]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertSee('data-discount-percentage required disabled', false);

        $this->post(route('clinic.bills.store', $appointment), [
            'discount_type' => 'none',
        ])->assertRedirectToRoute('clinic.billing.index');

        $this->assertDatabaseHas('bills', [
            'appointment_id' => $appointment->id,
            'discount_type' => 'none',
            'discount_value' => '0.00',
            'discount' => '0.00',
            'total' => '12000.00',
        ]);
    }

    public function test_bill_creation_records_a_verified_downpayment_and_displays_the_gcash_qr_for_the_balance(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00201');
        $service = Service::factory()->create(['price' => 1200]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertSee('Downpayment amount (₱)')
            ->assertSee('name="downpayment_method"', false);

        $this->post(route('clinic.bills.store', $appointment), [
            'discount_type' => 'none',
            'downpayment_amount' => '350.00',
            'downpayment_method' => 'gcash',
        ])->assertRedirectToRoute('clinic.billing.index');

        $bill = Bill::query()->where('appointment_id', $appointment->id)->firstOrFail();
        $payment = Payment::query()->sole();
        $receipt = Receipt::query()->sole();
        $this->assertDatabaseHas('bills', [
            'id' => $bill->id,
            'total' => '1200.00',
            'payment_status' => 'partially_paid',
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'bill_id' => $bill->id,
            'amount' => '350.00',
            'applied_amount' => '350.00',
            'method' => 'gcash',
            'processed_by' => $staff->id,
        ]);
        $this->assertDatabaseHas('receipts', [
            'id' => $receipt->id,
            'payment_id' => $payment->id,
        ]);
        $this->assertSame('billed', $appointment->fresh()->status);

        $this->get(route('clinic.billing.index'))
            ->assertSee('GCash QR payment')
            ->assertSee(asset('images/gcash-deposit-qr.png'), false)
            ->assertDontSee('PayMongo');
        $this->actingAs($patient->user)
            ->get(route('patient.billing'))
            ->assertSee('Pay your remaining balance with GCash')
            ->assertSee(asset('images/gcash-deposit-qr.png'), false)
            ->assertSee('Remaining balance');
    }

    public function test_bill_creation_rejects_a_downpayment_greater_than_the_final_total(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00202');
        $service = Service::factory()->create(['price' => 1200]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->post(route('clinic.bills.store', $appointment), [
                'discount_type' => 'none',
                'downpayment_amount' => '1,200.01',
                'downpayment_method' => 'gcash',
            ])
            ->assertSessionHasErrors([
                'downpayment_amount' => 'The downpayment cannot exceed the final bill total.',
            ]);

        $this->assertDatabaseCount('bills', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('receipts', 0);
        $this->assertSame('in_consultation', $appointment->fresh()->status);
    }

    public function test_new_bill_rejects_discount_percentages_outside_zero_to_one_hundred(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00122');
        $service = Service::factory()->create(['price' => 12000]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        foreach (['-0.01', '100.01'] as $percentage) {
            $this->actingAs($staff)
                ->post(route('clinic.bills.store', $appointment), [
                    'discount_value' => $percentage,
                ])
                ->assertSessionHasErrors('discount_value');
        }

        $this->assertDatabaseCount('bills', 0);
    }

    public function test_new_bill_accepts_a_full_hundred_percent_discount(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00123');
        $service = Service::factory()->create(['price' => 1000]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create([
            'treating_dentist_id' => $treatingDentist->id,
        ]);

        $this->actingAs($staff)
            ->post(route('clinic.bills.store', $appointment), [
                'discount_value' => '100',
            ])
            ->assertRedirectToRoute('clinic.billing.index');

        $this->assertDatabaseHas('bills', [
            'appointment_id' => $appointment->id,
            'discount_type' => 'percentage',
            'discount_value' => '100.00',
            'discount' => '1000.00',
            'total' => '0.00',
            'payment_status' => 'paid',
        ]);
    }

    public function test_opening_bill_creation_for_an_already_billed_appointment_redirects_to_its_bill(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00051');
        $appointment = Appointment::factory()->for($patient)->create(['status' => 'billed']);
        DentalRecord::factory()->for($patient)->for($appointment)->create();
        $bill = Bill::factory()->for($appointment)->create(['patient_id' => $patient->id]);

        $billingUrl = route('clinic.billing.index', ['bill' => $bill->id]).'#bill-'.$bill->id;

        $this->actingAs($staff)
            ->get(route('clinic.bills.create', $appointment))
            ->assertRedirect($billingUrl)
            ->assertSessionHas('status', 'A bill already exists for this appointment.');

        $this->assertDatabaseCount('bills', 1);
        $this->assertDatabaseHas('bills', ['id' => $bill->id, 'appointment_id' => $appointment->id]);
    }

    public function test_submitting_bill_creation_for_an_already_billed_appointment_redirects_without_creating_another_bill(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00052');
        $appointment = Appointment::factory()->for($patient)->create(['status' => 'billed']);
        DentalRecord::factory()->for($patient)->for($appointment)->create();
        $bill = Bill::factory()->for($appointment)->create(['patient_id' => $patient->id]);

        $billingUrl = route('clinic.billing.index', ['bill' => $bill->id]).'#bill-'.$bill->id;

        $this->actingAs($staff)
            ->post(route('clinic.bills.store', $appointment), ['discount_value' => '0'])
            ->assertRedirect($billingUrl)
            ->assertSessionHas('status', 'A bill already exists for this appointment.');

        $this->assertDatabaseCount('bills', 1);
        $this->assertDatabaseHas('bills', ['id' => $bill->id, 'appointment_id' => $appointment->id]);
        $this->assertSame('billed', $appointment->fresh()->status);
    }

    public function test_fixed_fee_cannot_be_overridden_by_a_submitted_final_price(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00042');
        $service = Service::create([
            'name' => 'Fixed Fee Treatment',
            'price' => 500,
            'requires_price_confirmation' => false,
            'is_active' => true,
        ]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'in_consultation',
        ]);
        DentalRecord::factory()->for($patient)->for($appointment)->create();

        $this->actingAs($staff)
            ->post(route('clinic.bills.store', $appointment), [
                'final_price' => '1.00',
                'confirm_final_price' => '1',
                'discount_value' => '0',
            ])
            ->assertSessionHasErrors('final_price');

        $this->assertDatabaseCount('bills', 0);
        $this->assertSame('in_consultation', $appointment->fresh()->status);
    }

    public function test_clinic_walk_in_can_be_completed_billed_and_paid_with_receipt(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $admin = User::factory()->create(['role' => 'admin']);
        $patientUser = User::factory()->create(['role' => 'patient']);
        $patient = Patient::create([
            'user_id' => $patientUser->id,
            'patient_number' => 'P-2026-00002',
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Test address',
        ]);
        $service = Service::create(['name' => 'Dental Cleaning', 'price' => 1800, 'is_active' => true]);

        $this->actingAs($staff)
            ->post(route('appointments.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'patient_id' => $patient->id,
                'service_id' => $service->id,
            ])
            ->assertRedirectToRoute('clinic.appointment-records');

        $appointment = Appointment::firstOrFail();
        $this->assertSame('checked_in', $appointment->status);
        $this->assertSame(0, $appointment->starts_at->minute % 30);
        $this->assertNotSame(12, $appointment->starts_at->hour);
        $this->assertDatabaseHas('queue_entries', ['appointment_id' => $appointment->id]);

        $this->post(route('appointments.transition', [$appointment, 'call']))->assertSessionHasNoErrors();
        $this->post(route('appointments.transition', [$appointment, 'consult']))->assertSessionHasNoErrors();
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);

        $this->actingAs($admin)
            ->post(route('clinic.records.store', $appointment), [
                'diagnosis' => 'Routine examination',
                'treatment' => 'Cleaning completed',
                'treating_dentist_id' => $treatingDentist->id,
            ])
            ->assertRedirect(route('clinic.appointment-records', [
                'date' => $appointment->starts_at->toDateString(),
                'status' => 'in_consultation',
                'appointment_id' => $appointment->id,
            ]).'#appointment-'.$appointment->id);

        $this->post(route('clinic.bills.store', $appointment), ['discount_value' => '0'])
            ->assertRedirectToRoute('clinic.billing.index');

        $bill = Bill::firstOrFail();
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'billed']);
        $this->actingAs($admin)
            ->post(route('appointments.transition', [$appointment, 'complete']))
            ->assertNotFound();

        $this->post(route('clinic.payments.store', $bill), [
            'method' => 'cash',
            'amount' => '500.00',
            'applied_amount' => '1800.00',
        ])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('payments', 0);

        $this->get(route('clinic.billing.index'))
            ->assertSee('data-money-input', false)
            ->assertSee('Amount received')
            ->assertSee('Apply to bill')
            ->assertSee('Unit F 2nd Floor, QMRC Building, Brookeside Lane, General Trias, Philippines, 4107')
            ->assertSee('0917 160 0541');

        $this->actingAs($patientUser)
            ->post(route('clinic.payments.store', $bill), [
                'method' => 'cash',
                'amount' => '1,800.00',
                'applied_amount' => '1,800.00',
            ])
            ->assertForbidden();
        $this->assertDatabaseCount('payments', 0);

        $this->actingAs($staff)->post(route('clinic.payments.store', $bill), [
            'method' => 'cash',
            'amount' => '2,000.00',
            'applied_amount' => '1,800.00',
        ])->assertRedirect();

        $this->assertDatabaseHas('payments', [
            'bill_id' => $bill->id,
            'amount' => '2000.00',
            'applied_amount' => '1800.00',
            'change_amount' => '200.00',
        ]);
        $this->assertDatabaseHas('bills', ['id' => $bill->id, 'payment_status' => 'paid']);
        $this->assertDatabaseHas('appointments', ['id' => $appointment->id, 'status' => 'completed']);
        $this->actingAs($patientUser)
            ->get(route('patient.billing'))
            ->assertSee('Bill Details')
            ->assertSee('Dental Cleaning')
            ->assertSee('Bill date')
            ->assertSee('Total amount')
            ->assertSee('₱1,800.00')
            ->assertSee('Amount paid')
            ->assertSee('Remaining balance')
            ->assertSee('₱0.00')
            ->assertSee('Paid')
            ->assertSee('Payment history')
            ->assertSee('Cash payment')
            ->assertSee('Payment date')
            ->assertSee('Preview Payment Receipt')
            ->assertDontSee($bill->bill_number)
            ->assertDontSee('Print / save PDF');
        $this->actingAs($staff)
            ->get(route('clinic.appointment-records'))
            ->assertDontSee('>Complete</button>', false)
            ->assertSee('completed');
        $this->actingAs($admin)
            ->get(route('clinic.appointment-records'))
            ->assertSee('View bill')
            ->assertSee(route('clinic.billing.index', ['bill' => $bill->id]).'#bill-'.$bill->id, false);
        $otherBill = Bill::factory()->create();
        $this->get(route('clinic.billing.index', ['bill' => $bill->id]))
            ->assertSee($bill->bill_number)
            ->assertSee($otherBill->bill_number)
            ->assertSee('selected-bill', false)
            ->assertSee('Unit F 2nd Floor, QMRC Building, Brookeside Lane, General Trias, Philippines, 4107')
            ->assertSee('0917 160 0541');
        $receipt = Receipt::firstOrFail();
        $this->assertDatabaseHas('receipts', ['id' => $receipt->id]);
        $this->assertDatabaseCount('sms_logs', 0);

        $this->actingAs($patientUser)
            ->get(route('patient.billing.receipts.preview', ['bill' => $bill, 'receipt' => $receipt]))
            ->assertOk()
            ->assertSee('Payment Receipt Preview')
            ->assertSee('Payment date')
            ->assertSee('Payment method / provider')
            ->assertSee('Amount applied')
            ->assertSee($receipt->receipt_number)
            ->assertDontSee('data-print-receipt', false)
            ->assertDontSee('Print / save PDF')
            ->assertDontSee($bill->bill_number)
            ->assertDontSee($receipt->payment->transaction_id)
            ->assertSee('Doc Brigs Dental Care')
            ->assertSee(asset('images/landing/doc-brigs-logo.png'))
            ->assertSee('ACKNOWLEDGEMENT RECEIPT (AR) ONLY')
            ->assertSee('ACKNOWLEDGEMENT RECEIPT ONLY – This document acknowledges receipt of payment and is not an Official Receipt or a BIR-compliant Sales Invoice.')
            ->assertSee('Unit F 2nd Floor, QMRC Building, Brookeside Lane, General Trias, Philippines, 4107')
            ->assertSee('0917 160 0541')
            ->assertDontSee('onclick="window.print()"', false);
        $this->actingAs($patientUser)
            ->get(route('receipts.show', $receipt))
            ->assertNotFound();
        $this->actingAs($admin)
            ->get(route('receipts.show', $receipt))
            ->assertSee('data-print-receipt', false)
            ->assertSee('Print')
            ->assertSee($receipt->payment->transaction_id)
            ->assertSee($bill->bill_number)
            ->assertSee('Processed by')
            ->assertSee($staff->name);
        $otherPatient = User::factory()->create(['role' => 'patient']);
        $this->actingAs($otherPatient)->get(route('receipts.show', $receipt))->assertNotFound();
    }

    public function test_billing_and_dental_history_show_only_services_from_their_related_records(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00038');
        $otherPatient = $this->createPatient('P-2026-00039');
        $service = Service::create(['name' => 'Patient-specific cleaning', 'price' => 1800, 'is_active' => true]);
        $unrelatedService = Service::create(['name' => 'Other patient procedure', 'price' => 900, 'is_active' => true]);
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'duration_minutes' => 30,
            'starts_at' => '2026-10-05 10:00:00',
        ]);
        $record = DentalRecord::factory()->for($patient)->for($appointment)->create([
            'created_by' => $staff->id,
            'notes' => 'Patient-specific clinical note.',
        ]);
        $unrelatedAppointment = Appointment::factory()->for($otherPatient)->for($unrelatedService)->create();
        DentalRecord::factory()->for($patient)->for($unrelatedAppointment)->create();
        $unrelatedBill = Bill::factory()->for($otherPatient)->for($unrelatedAppointment)->create([
            'bill_number' => 'B-OTHER-PATIENT',
        ]);
        $unrelatedBill->items()->create([
            'service_id' => $unrelatedService->id,
            'service_name' => 'Other patient bill item',
            'quantity' => 1,
            'unit_price' => 900,
            'subtotal' => 900,
        ]);
        $bill = Bill::factory()->for($patient)->for($appointment)->create([
            'total' => 3850,
            'payment_status' => 'partially_paid',
        ]);
        $payment = Payment::factory()->for($bill)->create([
            'amount' => 1000,
            'applied_amount' => 1000,
        ]);
        $receipt = Receipt::factory()->for($payment)->create();
        $bill->items()->createMany([
            [
                'service_id' => $service->id,
                'service_name' => $service->name,
                'quantity' => 2,
                'unit_price' => 1800,
                'subtotal' => 3600,
            ],
            [
                'service_id' => null,
                'service_name' => 'Historical bill item',
                'quantity' => 1,
                'unit_price' => 250,
                'subtotal' => 250,
            ],
        ]);

        $this->actingAs($patient->user)
            ->get(route('patient.billing'))
            ->assertSee('ACKNOWLEDGEMENT RECEIPT (AR) ONLY')
            ->assertSee('ACKNOWLEDGEMENT RECEIPT ONLY – This document acknowledges receipt of payment and is not an Official Receipt or a BIR-compliant Sales Invoice.')
            ->assertSee('Patient-specific cleaning')
            ->assertSee('Historical bill item')
            ->assertDontSee('Other patient procedure')
            ->assertDontSee('Other patient bill item')
            ->assertSee('Patient-specific cleaning × 2')
            ->assertSee('(₱1,800.00 each)')
            ->assertSee('₱3,600.00')
            ->assertSee('Bill Details')
            ->assertSee('Bill date')
            ->assertSee('Total amount')
            ->assertSee('Amount paid')
            ->assertSee('Remaining balance')
            ->assertSee('Partially Paid')
            ->assertSee('₱1,000.00')
            ->assertSee('₱2,850.00')
            ->assertSee('Payment history')
            ->assertSee('Preview Payment Receipt')
            ->assertSee(route('patient.billing.receipts.preview', ['bill' => $bill, 'receipt' => $receipt]), false)
            ->assertDontSee('B-2026-');

        $this->get(route('patient.records'))
            ->assertSee('Services Performed')
            ->assertSee('Patient-specific cleaning')
            ->assertSee('Patient-specific clinical note.')
            ->assertDontSee('Other patient procedure');

        $this->actingAs($staff)
            ->get(route('clinic.patients.show', $patient))
            ->assertSee('Dental history')
            ->assertSee('Patient-specific cleaning')
            ->assertSee('Patient-specific clinical note.')
            ->assertSee('No services recorded for this dental record.')
            ->assertDontSee('Other patient procedure');

        $this->assertDatabaseHas('dental_records', ['id' => $record->id, 'patient_id' => $patient->id]);
    }

    public function test_audit_log_search_and_filters_render_matching_entries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        DB::table('audit_logs')->insert([
            [
                'user_id' => $admin->id,
                'role' => 'admin',
                'action' => 'appointment_rescheduled',
                'module' => 'appointments',
                'record_type' => 'Appointment',
                'record_id' => '51',
                'description' => 'Changed from 2026-10-15 09:00 to 2026-10-16 09:00.',
                'created_at' => '2026-10-10 01:00:00',
                'updated_at' => '2026-10-10 01:00:00',
            ],
            [
                'user_id' => $admin->id,
                'role' => 'admin',
                'action' => 'payment_processed',
                'module' => 'payments',
                'record_type' => 'Payment',
                'record_id' => '52',
                'description' => 'A payment was recorded.',
                'created_at' => '2026-10-10 02:00:00',
                'updated_at' => '2026-10-10 02:00:00',
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.audit-logs', [
                'search' => 'rescheduled',
                'module' => 'appointments',
                'from' => '2026-10-10',
                'to' => '2026-10-10',
                'sort' => 'oldest',
            ]))
            ->assertOk()
            ->assertSee('Changed from 2026-10-15 09:00 to 2026-10-16 09:00.')
            ->assertDontSee('A payment was recorded.')
            ->assertSee('Appointments');
    }

    public function test_doctor_scheduled_appointments_are_date_only_and_require_front_desk_approval(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $patient = $this->createPatient('P-2026-00011');
        $service = Service::create(['name' => 'Date-only doctor booking', 'price' => 500, 'is_active' => true]);

        $this->actingAs($doctor)
            ->get(route('appointments.index'))
            ->assertDontSee('name="appointment_time"', false)
            ->assertSee('no time slot is assigned')
            ->assertDontSee('>Approve<', false)
            ->assertDontSee('>Reject<', false);

        $this->post(route('appointments.store'), [
            'branch_id' => $this->generalTriasBranchId(),
            'patient_id' => $patient->id,
            'booking_mode' => 'appointment',
            'service_id' => $service->id,
            'appointment_date' => '2026-10-05',
        ])->assertRedirectToRoute('clinic.appointment-records')
            ->assertSessionHas('status', 'Appointment request submitted for front-desk approval.');

        $appointment = Appointment::firstOrFail();
        $this->assertSame('appointment', $appointment->type);
        $this->assertSame('pending', $appointment->status);
        $this->assertSame('2026-10-05 00:00:00', $appointment->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);

        $this->post(route('appointments.transition', [$appointment, 'approve']))
            ->assertForbidden();
        $this->assertSame('pending', $appointment->fresh()->status);

        $frontDesk = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $this->actingAs($frontDesk)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'appointment_date' => '2026-10-05',
                'daily_limit' => 1,
            ])
            ->assertRedirect();
        $this->post(route('appointments.transition', [$appointment, 'approve']))
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $appointment->fresh()->status);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_patient_booking_and_rescheduling_reject_time_based_input(): void
    {
        $this->travelTo('2026-10-04 08:00:00');

        $patient = $this->createPatient('P-2026-00015');
        $service = Service::create(['name' => 'Date-only service', 'price' => 500, 'is_active' => true]);
        $this->actingAs($patient->user)->get(route('appointments.index'))
            ->assertDontSee('name="appointment_time"', false)
            ->assertDontSee('Appointment Time');

        $this->post(route('appointments.store'), [
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'appointment_date' => '2026-10-05',
            'appointment_time' => '10:00',
            'starts_at' => '2026-10-05T10:00',
        ])->assertSessionHasErrors(['appointment_time', 'starts_at']);

        $this->assertDatabaseCount('appointments', 0);

        $appointment = Appointment::create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'type' => 'online',
            'starts_at' => '2026-10-05 00:00:00',
            'status' => 'pending',
        ]);
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $this->generalTriasBranchId(),
        ]);

        $this->actingAs($staff)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'appointment_date' => '2026-10-06',
                'appointment_time' => '10:00',
            ])
            ->assertSessionHasErrors('appointment_time');

        $this->assertSame('2026-10-05 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_full_schedule_shows_all_historical_appointments_until_a_date_is_selected(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00016');
        $service = Service::create(['name' => 'Historical schedule test', 'price' => 500, 'is_active' => true]);

        foreach ([
            '2026-09-13 09:00:00',
            '2026-10-01 15:30:00',
            '2026-10-02 13:00:00',
            '2026-10-03 16:50:00',
        ] as $startsAt) {
            Appointment::create([
                'patient_id' => $patient->id,
                'branch_id' => $this->generalTriasBranchId(),
                'service_id' => $service->id,
                'type' => 'online',
                'starts_at' => $startsAt,
                'status' => 'pending',
            ]);
        }

        $this->actingAs($staff)
            ->get(route('dashboard'))
            ->assertSee('href="'.route('appointments.index').'"', false);

        $this->get(route('clinic.appointment-records'))
            ->assertSee('value=""', false)
            ->assertSee('Sep 13, 2026')
            ->assertSee('Oct 1, 2026')
            ->assertSee('Oct 2, 2026')
            ->assertSee('Oct 3, 2026');

        $this->get(route('clinic.appointment-records').'?date=')
            ->assertSee('value=""', false)
            ->assertSee('Sep 13, 2026')
            ->assertSee('Oct 1, 2026')
            ->assertSee('Oct 2, 2026')
            ->assertSee('Oct 3, 2026');

        $this->get(route('clinic.appointment-records', ['date' => '2026-10-01']))
            ->assertSee('Oct 1, 2026')
            ->assertDontSee('Sep 13, 2026')
            ->assertDontSee('Oct 2, 2026');

        $this->assertDatabaseCount('appointments', 4);
        $this->assertDatabaseHas('appointments', [
            'patient_id' => $patient->id,
            'starts_at' => '2026-09-13 09:00:00',
        ]);
    }

    public function test_manual_appointment_completion_action_is_no_longer_available(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = $this->createPatient('P-2026-00012');
        $service = Service::create(['name' => 'Consultation', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'billed',
        ]);
        $bill = Bill::factory()->create([
            'patient_id' => $patient->id,
            'appointment_id' => $appointment->id,
            'payment_status' => 'paid',
            'total' => 500,
        ]);

        $this->actingAs($admin)
            ->post(route('appointments.transition', [$appointment, 'complete']))
            ->assertNotFound();
        $this->assertSame('billed', $appointment->fresh()->status);

        $bill->items()->create([
            'service_id' => $service->id,
            'service_name' => $service->name,
            'quantity' => 1,
            'unit_price' => 500,
            'subtotal' => 500,
        ]);
        $this->post(route('appointments.transition', [$appointment, 'complete']))
            ->assertNotFound();
        $this->assertSame('billed', $appointment->fresh()->status);
    }

    public function test_zero_balance_bill_completes_automatically_after_treatment_is_recorded(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = $this->createPatient('P-2026-00014');
        $service = Service::create(['name' => 'Complimentary consultation', 'price' => 0, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'in_consultation',
        ]);
        $treatingDentist = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $appointment->branch_id,
        ]);

        $this->actingAs($admin)
            ->post(route('clinic.records.store', $appointment), [
                'diagnosis' => 'Routine check',
                'treatment' => 'No charge',
                'treating_dentist_id' => $treatingDentist->id,
            ])
            ->assertRedirect(route('clinic.appointment-records', [
                'date' => $appointment->starts_at->toDateString(),
                'status' => 'in_consultation',
                'appointment_id' => $appointment->id,
            ]).'#appointment-'.$appointment->id);
        $this->post(route('clinic.bills.store', $appointment), ['discount_value' => '0'])
            ->assertRedirectToRoute('clinic.billing.index');

        $bill = Bill::firstOrFail();
        $this->assertSame('paid', $bill->payment_status);
        $this->assertSame('0.00', $bill->total);
        $this->assertSame('completed', $appointment->fresh()->status);
    }

    public function test_check_in_creates_a_valid_queue_number_without_truncating(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00015');
        $service = Service::create(['name' => 'Dental Check-up', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'approved',
            'starts_at' => now(config('clinic.timezone'))->setTime(9, 0),
        ]);

        $this->actingAs($staff)->get(route('appointments.index'))
            ->assertDontSee('Check in');

        $this->post(route('clinic.queue.check-in', $appointment))
            ->assertRedirectToRoute('clinic.queue.index')
            ->assertSessionHas('status', 'Appointment checked in and added to the queue.');

        $this->assertDatabaseHas('queue_entries', ['appointment_id' => $appointment->id, 'status' => 'waiting']);
        $this->assertSame('checked_in', $appointment->fresh()->status);
        $this->assertDatabaseCount('audit_logs', 1);

        $this->post(route('clinic.queue.check-in', $appointment))
            ->assertSessionHasErrors('status');
        $this->post(route('appointments.transition', [$appointment, 'check-in']))
            ->assertNotFound();

        $queueEntry = $appointment->fresh()->queueEntry;
        $this->assertNotNull($queueEntry);
        $this->assertMatchesRegularExpression('/^Q-\d{3}$/', $queueEntry->queue_number);
        $this->assertLessThanOrEqual(20, mb_strlen($queueEntry->queue_number));
        $this->assertDatabaseCount('queue_entries', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_staff_can_check_in_an_approved_appointment_scheduled_for_another_day(): void
    {
        $this->travelTo('2026-10-20 08:00:00');

        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00043');
        $service = Service::create(['name' => 'Future appointment check-in', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'approved',
            'starts_at' => '2026-10-23 00:00:00',
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.queue.index'))
            ->assertSee('Approved appointments ready for check-in')
            ->assertSee('appointments scheduled for another day')
            ->assertSee('Oct 23, 2026')
            ->assertDontSee('Oct 23, 2026 at');

        $this->post(route('clinic.queue.check-in', $appointment))
            ->assertRedirectToRoute('clinic.queue.index')
            ->assertSessionHas('status', 'Appointment checked in and added to the queue.');

        $this->assertSame('checked_in', $appointment->fresh()->status);
        $this->assertDatabaseHas('queue_entries', [
            'appointment_id' => $appointment->id,
            'queue_date' => '2026-10-20 00:00:00',
            'status' => 'waiting',
        ]);
        $this->assertSame('2026-10-23 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_staff_cannot_check_in_an_approved_appointment_from_a_past_day(): void
    {
        $this->travelTo('2026-10-20 08:00:00');

        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00044');
        $service = Service::create(['name' => 'Past appointment check-in', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'approved',
            'starts_at' => '2026-10-19 10:00:00',
        ]);

        $this->actingAs($staff)
            ->get(route('clinic.queue.index'))
            ->assertDontSee('Past appointment check-in');

        $this->from(route('clinic.queue.index'))
            ->post(route('clinic.queue.check-in', $appointment))
            ->assertRedirectToRoute('clinic.queue.index')
            ->assertSessionHasErrors([
                'status' => 'Past appointments cannot be checked in.',
            ]);

        $this->assertSame('approved', $appointment->fresh()->status);
        $this->assertDatabaseCount('queue_entries', 0);
    }

    public function test_doctors_can_reschedule_appointments_by_date_without_slot_reservations(): void
    {
        $this->travelTo('2026-10-09 16:30:00');

        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $patient = $this->createPatient('P-2026-00035');
        $service = Service::create(['name' => 'Doctor date reschedule test', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'branch_id' => $this->generalTriasBranchId(),
            'service_id' => $service->id,
            'status' => 'approved',
            'starts_at' => '2026-10-10 10:00:00',
        ]);

        $frontDesk = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $this->generalTriasBranchId(),
        ]);
        $this->actingAs($frontDesk)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'appointment_date' => '2026-10-12',
                'daily_limit' => 1,
            ])
            ->assertRedirect();

        $this->actingAs($doctor)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'appointment_date' => '2026-10-12',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-12 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'appointment_rescheduled']);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_reschedule_a_scheduled_date_without_time_cutoffs(string $role): void
    {
        $this->travelTo('2026-10-10 05:30:00');

        $user = User::factory()->create(['role' => $role]);
        $patient = $this->createPatient('P-2026-00042');
        $service = Service::create(['name' => 'Date-only cutoff test', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'status' => 'approved',
            'starts_at' => '2026-10-10 10:00:00',
        ]);
        $this->actingAs($user)
            ->post(route('clinic.appointment-capacities.store'), [
                'branch_id' => $appointment->branch_id,
                'appointment_date' => '2026-10-12',
                'daily_limit' => 1,
            ])
            ->assertRedirect();
        $this->actingAs($user)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'appointment_date' => '2026-10-12',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-10-12 00:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('appointment_slots', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'appointment_rescheduled']);
    }

    public function test_service_duration_does_not_limit_date_only_requests(): void
    {
        $this->travelTo('2026-10-04 08:00:00');
        Storage::fake('local');

        $firstPatient = $this->createPatient('P-2026-00036');
        $secondPatient = $this->createPatient('P-2026-00037');
        $service = Service::create([
            'name' => 'Sixty-minute date-only treatment',
            'price' => 500,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);

        $this->actingAs($firstPatient->user)
            ->post(route('appointments.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'service_id' => $service->id,
                'appointment_date' => '2026-10-05',
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('first-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index');

        $this->actingAs($secondPatient->user)
            ->post(route('appointments.store'), [
                'branch_id' => $this->generalTriasBranchId(),
                'service_id' => $service->id,
                'appointment_date' => '2026-10-05',
                'payment_method' => 'gcash',
                'payment_proof' => UploadedFile::fake()->image('second-receipt.png'),
            ])
            ->assertRedirectToRoute('appointments.index')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('appointments', 2);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_call_and_no_show_are_available_only_from_patient_queue(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = $this->createPatient('P-2026-00013');
        $service = Service::create(['name' => 'Dental Exam', 'price' => 500, 'is_active' => true]);
        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'type' => 'walk_in',
            'status' => 'checked_in',
            'starts_at' => today(config('clinic.timezone'))->setTime(10, 0),
        ]);
        $queueEntry = QueueEntry::factory()->create([
            'appointment_id' => $appointment->id,
            'queue_date' => today(config('clinic.timezone')),
            'queue_number' => 'Q-001',
            'status' => 'waiting',
        ]);

        $this->actingAs($staff)->get(route('clinic.queue.index'))
            ->assertOk()
            ->assertSee('Walk-in appointment')
            ->assertSee('Call patient')
            ->assertSee('No show');
        $this->get(route('appointments.index'))
            ->assertDontSee('Call patient')
            ->assertDontSee(route('appointments.transition', [$appointment, 'no-show']));

        $this->post(route('appointments.transition', [$appointment, 'call']))->assertSessionHasNoErrors();
        $this->assertSame('called', $queueEntry->fresh()->status);
        $this->get(route('appointments.index'))->assertDontSee('Start visit');
        $this->get(route('clinic.queue.index'))->assertSee('Start visit')->assertSee('No show');
        $this->post(route('appointments.transition', [$appointment, 'no-show']))->assertSessionHasNoErrors();
        $this->assertSame('no_show', $appointment->fresh()->status);
        $this->assertDatabaseCount('queue_entries', 1);
    }

    public function test_admin_and_patient_portal_pages_render(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patientUser = User::factory()->create(['role' => 'patient']);
        $patient = Patient::create([
            'user_id' => $patientUser->id,
            'patient_number' => 'P-2026-00005',
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Test address',
        ]);

        $this->actingAs($admin);
        foreach ([
            'dashboard',
            'appointments.index',
            'clinic.patients.index',
            'clinic.patients.show',
            'clinic.queue.index',
            'clinic.services.index',
            'clinic.billing.index',
            'clinic.rfid.index',
            'clinic.rfid.scan',
            'admin.staff.index',
            'admin.reports',
            'admin.audit-logs',
            'admin.sms-logs',
        ] as $routeName) {
            $parameters = $routeName === 'clinic.patients.show' ? [$patient] : [];
            $this->get(route($routeName, $parameters))->assertOk();
        }

        $this->actingAs($patientUser);
        foreach (['dashboard', 'appointments.index', 'patient.records', 'patient.billing', 'patient.notifications'] as $routeName) {
            $this->get(route($routeName))->assertOk();
        }

        $staff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($staff)
            ->get(route('admin.reports'))
            ->assertForbidden();
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-admin-statistics', false);
    }

    public function test_admin_statistics_graphs_follow_the_selected_period_and_database_records(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 12:00:00', config('clinic.timezone')));

        $patient = $this->createPatient('P-2026-00601');
        $service = Service::factory()->create(['price' => 500]);
        Appointment::factory()->for($patient)->for($service)->create([
            'starts_at' => '2026-10-21 09:00:00',
            'status' => 'completed',
        ]);
        Appointment::factory()->for($patient)->for($service)->create([
            'starts_at' => '2026-10-21 10:00:00',
            'status' => 'pending',
        ]);
        Appointment::factory()->for($patient)->for($service)->create([
            'starts_at' => '2026-10-20 10:00:00',
            'status' => 'cancelled',
        ]);

        $bill = Bill::factory()->for($patient)->create([
            'total' => '500.00',
            'payment_status' => 'partially_paid',
        ]);
        Payment::factory()->for($bill)->create([
            'amount' => '125.00',
            'applied_amount' => '100.00',
            'created_at' => '2026-10-21 11:00:00',
            'updated_at' => '2026-10-21 11:00:00',
        ]);
        Payment::factory()->for($bill)->create([
            'amount' => '250.00',
            'applied_amount' => '250.00',
            'created_at' => '2026-10-20 11:00:00',
            'updated_at' => '2026-10-20 11:00:00',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('dashboard', ['statistics_period' => 'week']))
            ->assertOk()
            ->assertSee('data-admin-statistics', false)
            ->assertSee('data-appointments-trend', false)
            ->assertSee('data-revenue-trend', false)
            ->assertSee('data-appointment-statuses', false)
            ->assertSee('Completed')
            ->assertSee('Pending')
            ->assertSee('1 appointment');

        $this->get(route('admin.reports', [
            'from' => '2026-10-21',
            'to' => '2026-10-21',
        ]))
            ->assertOk()
            ->assertSee('data-report-statistics', false)
            ->assertSee('data-report-appointments', false)
            ->assertSee('data-report-revenue', false)
            ->assertSee('data-report-statuses', false)
            ->assertSee('₱100.00')
            ->assertSee('Completed appointments')
            ->assertSee('Cancelled appointments');
    }

    public function test_report_cards_open_paginated_details_matching_selected_dates_and_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 12:00:00', config('clinic.timezone')));
        $admin = User::factory()->create(['role' => 'admin']);
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $service = Service::factory()->create(['name' => 'Report Details Cleaning']);
        $generalPatient = $this->createPatient('P-REPORT-DETAIL-001');
        $generalPatient->forceFill([
            'created_at' => '2026-10-21 02:00:00',
            'updated_at' => '2026-10-21 02:00:00',
        ])->save();
        $otherPatient = $this->createPatient('P-REPORT-DETAIL-002');
        $otherPatient->forceFill([
            'created_at' => '2026-10-21 03:00:00',
            'updated_at' => '2026-10-21 03:00:00',
        ])->save();
        $completedWalkIn = Appointment::factory()
            ->for($generalPatient)
            ->for($generalTrias)
            ->for($service)
            ->create([
                'starts_at' => '2026-10-21 10:00:00',
                'status' => 'completed',
                'type' => 'walk_in',
            ]);
        Appointment::factory()
            ->for($generalPatient)
            ->for($generalTrias)
            ->for($service)
            ->create([
                'starts_at' => '2026-10-21 11:00:00',
                'status' => 'cancelled',
                'type' => 'online',
            ]);
        $otherBranchAppointment = Appointment::factory()
            ->for($otherPatient)
            ->for($dasmarinas)
            ->for($service)
            ->create([
                'starts_at' => '2026-10-21 12:00:00',
                'status' => 'completed',
                'type' => 'online',
            ]);
        $generalBill = Bill::factory()->for($generalPatient)->for($completedWalkIn)->create([
            'bill_number' => 'B-REPORT-DETAIL-001',
            'total' => '300.00',
        ]);
        $otherBill = Bill::factory()->for($otherPatient)->for($otherBranchAppointment)->create([
            'bill_number' => 'B-REPORT-DETAIL-002',
            'total' => '500.00',
        ]);
        Payment::factory()->for($generalBill)->create([
            'applied_amount' => '120.00',
            'created_at' => '2026-10-21 02:30:00',
            'updated_at' => '2026-10-21 02:30:00',
        ]);
        Payment::factory()->for($generalBill)->create([
            'applied_amount' => '80.00',
            'created_at' => '2026-10-20 15:59:59',
            'updated_at' => '2026-10-20 15:59:59',
        ]);
        Payment::factory()->for($otherBill)->create([
            'applied_amount' => '500.00',
            'created_at' => '2026-10-21 03:00:00',
            'updated_at' => '2026-10-21 03:00:00',
        ]);

        $reportPage = $this->actingAs($admin)
            ->get(route('admin.reports', [
                'from' => '2026-10-21',
                'to' => '2026-10-21',
                'branch_id' => $generalTrias->id,
            ]));
        $reportPage->assertOk()
            ->assertSee('print-hidden', false)
            ->assertSee('>Print</button>', false)
            ->assertSee('Generated October 21, 2026 · 12:00 PM')
            ->assertSee('data-report-detail="appointments"', false)
            ->assertSee('data-report-detail="walk_ins"', false)
            ->assertSee('data-report-detail="completed"', false)
            ->assertSee('data-report-detail="cancelled"', false)
            ->assertSee('data-report-detail="new_patients"', false)
            ->assertSee('data-report-detail="revenue"', false);
        $this->assertSame(2, $reportPage->viewData('appointments'));
        $this->assertSame(1, $reportPage->viewData('walkIns'));
        $this->assertSame(1, $reportPage->viewData('completed'));
        $this->assertSame(1, $reportPage->viewData('cancelled'));
        $this->assertSame(1, $reportPage->viewData('newPatients'));
        $this->assertSame(120.0, (float) $reportPage->viewData('revenue'));

        $detailsUrl = route('admin.reports.details');
        $filters = [
            'from' => '2026-10-21',
            'to' => '2026-10-21',
            'branch_id' => $generalTrias->id,
        ];
        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'appointments', ...$filters]))
            ->assertOk()
            ->assertJsonPath('title', 'Appointments')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('records.0.name', $generalPatient->user->name)
            ->assertJsonPath('records.0.branch', 'General Trias Branch')
            ->assertJsonPath('records.0.services', 'Report Details Cleaning');

        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'walk_ins', ...$filters]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('records.0.type', 'Walk-in');
        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'completed', ...$filters]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('records.0.status', 'Completed');
        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'cancelled', ...$filters]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('records.0.status', 'Cancelled');
        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'new_patients', ...$filters]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('records.0.patient_id', 'P-REPORT-DETAIL-001');
        $this->get($detailsUrl.'?'.http_build_query(['metric' => 'revenue', ...$filters]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('records.0.bill_number', 'B-REPORT-DETAIL-001')
            ->assertJsonPath('records.0.amount', '₱120.00');

        $this->actingAs(User::factory()->create(['role' => 'staff']))
            ->get(route('admin.reports.details', [
                'metric' => 'appointments',
                ...$filters,
            ]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->getJson(route('admin.reports.details', [
                'metric' => 'unknown_metric',
                ...$filters,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('metric');
    }

    private function createPatient(string $patientNumber): Patient
    {
        $user = User::factory()->create(['role' => 'patient']);

        return Patient::create([
            'user_id' => $user->id,
            'patient_number' => $patientNumber,
            'date_of_birth' => '1990-01-01',
            'gender' => 'other',
            'address' => 'Test address',
        ]);
    }

    public function test_appointment_reminder_command_is_not_registered(): void
    {
        $this->assertArrayNotHasKey('clinic:send-appointment-reminders', Artisan::all());
    }

    public function test_sms_logs_only_show_appointment_approvals_and_rejections(): void
    {
        config()->set('clinic.timezone', 'Asia/Manila');
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = Patient::factory()->for(User::factory()->state(['role' => 'patient']))->create();
        SmsLog::factory()->for($patient)->create([
            'type' => 'appointment_approve',
            'message' => 'Approval SMS',
            'created_at' => '2026-11-05 03:18:00',
        ]);
        SmsLog::factory()->for($patient)->create([
            'type' => 'appointment_reject',
            'message' => 'Rejection SMS',
        ]);
        SmsLog::factory()->for($patient)->create([
            'type' => 'payment',
            'message' => 'Legacy payment SMS',
        ]);
        SmsLog::factory()->for($patient)->create([
            'type' => 'appointment_reminder',
            'message' => 'Legacy reminder SMS',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.sms-logs'))
            ->assertSee('Approval SMS')
            ->assertSee('Rejection SMS')
            ->assertSee('Nov 5, 2026 11:18 AM')
            ->assertDontSee('Legacy payment SMS')
            ->assertDontSee('Legacy reminder SMS');

        $this->actingAs($patient->user)
            ->get(route('patient.notifications'))
            ->assertSee('Approval SMS')
            ->assertSee('Rejection SMS')
            ->assertDontSee('Legacy payment SMS')
            ->assertDontSee('Legacy reminder SMS');
    }
}
