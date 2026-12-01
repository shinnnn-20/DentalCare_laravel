<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentBranchSupportTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_filter_appointments_by_branch_with_other_filters(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $patient = Patient::factory()->for(User::factory()->create(['name' => 'Branch Search Patient']))->create();
        $service = Service::factory()->create(['name' => 'Branch Search Cleaning']);
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $matching = Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $generalTrias->id,
            'starts_at' => '2026-10-26 10:00:00',
            'status' => 'pending',
        ]);
        Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $dasmarinas->id,
            'starts_at' => '2026-10-26 10:30:00',
            'status' => 'pending',
        ]);
        $unassigned = Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => null,
            'starts_at' => '2026-10-26 11:00:00',
            'status' => 'pending',
        ]);

        $this->actingAs($user)
            ->get(route('clinic.appointment-records', [
                'branch_id' => $generalTrias->id,
                'date' => '2026-10-26',
                'status' => 'pending',
                'search' => 'Branch Search Patient',
            ]))
            ->assertOk()
            ->assertSee('Filter by Branch')
            ->assertSee('data-label="Branch"', false)
            ->assertSee('General Trias Branch')
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->total() === 1
                && $appointments->getCollection()->sole()->id === $matching->id);

        $this->actingAs($user)
            ->get(route('clinic.appointment-records', ['branch_id' => 'unassigned']))
            ->assertOk()
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->total() === 1
                && $appointments->getCollection()->sole()->id === $unassigned->id);

        $this->actingAs($user)
            ->get(route('clinic.appointment-records', ['search' => (string) $matching->id]))
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->getCollection()
                ->contains(fn (Appointment $appointment): bool => $appointment->id === $matching->id));

        $this->actingAs($user)
            ->get(route('clinic.appointment-records', ['search' => 'Branch Search Cleaning']))
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->total() === 3);

        $this->actingAs($user)
            ->get(route('clinic.appointment-records'))
            ->assertViewHas('appointments', fn ($appointments): bool => $appointments->total() === 3);
    }

    public function test_staff_appointment_records_are_separated_and_ordered_by_workflow_status(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->for(User::factory()->create(['name' => 'Records Patient']))->create();
        $service = Service::factory()->create(['name' => 'Records Cleaning']);
        $ongoingAppointments = collect([
            ['checked_in', '2026-10-20 10:00:00'],
            ['waiting', '2026-10-20 10:30:00'],
            ['in_consultation', '2026-10-20 11:00:00'],
            ['billed', '2026-10-20 11:30:00'],
        ])->map(fn (array $appointment): Appointment => Appointment::factory()
            ->for($patient)
            ->for($service)
            ->create([
                'status' => $appointment[0],
                'starts_at' => $appointment[1],
            ]));
        $pending = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'pending',
            'starts_at' => '2026-11-02 10:00:00',
        ]);
        $completed = Appointment::factory()->for($patient)->for($service)->create([
            'status' => 'completed',
            'starts_at' => '2026-11-04 10:00:00',
        ]);

        $this->actingAs($staff)
            ->get(route('appointments.index'))
            ->assertSee('Appointment Records')
            ->assertSee('Select Dental Treatment')
            ->assertSee('data-service-category-trigger', false)
            ->assertSee('data-service-category-search', false)
            ->assertSee('data-service-category-option', false)
            ->assertDontSee('Filter by Branch')
            ->assertDontSee('id="appointment-'.$pending->id.'"', false);

        $response = $this->get(route('clinic.appointment-records'));
        $expectedOngoingRows = $ongoingAppointments
            ->sortByDesc('starts_at')
            ->map(fn (Appointment $appointment): string => 'id="appointment-'.$appointment->id.'"')
            ->all();
        $response->assertSeeInOrder([
            'Ongoing Appointments',
            ...$expectedOngoingRows,
            'Pending Appointments',
            'id="appointment-'.$pending->id.'"',
            'Follow-up appointments',
            'Other Appointments',
            'id="appointment-'.$completed->id.'"',
        ], false)
            ->assertSee('Approve')
            ->assertSee('Reject')
            ->assertSee('overflow-x-auto');

        $this->assertDatabaseCount('appointments', 6);

        $this->actingAs(User::factory()->create(['role' => 'doctor']))
            ->get(route('clinic.appointment-records'))
            ->assertForbidden();
    }

    public static function clinicStaffRoles(): array
    {
        return [
            'admin' => ['admin'],
            'staff' => ['staff'],
        ];
    }

    public function test_branch_availability_is_independent_and_new_bookings_persist_the_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $service = Service::factory()->create(['duration_minutes' => 30]);
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();

        Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $generalTrias->id,
            'starts_at' => '2026-10-26 00:00:00',
            'duration_minutes' => 30,
            'type' => 'online',
            'status' => 'approved',
        ]);
        DB::table('appointment_day_capacities')->insert([
            'branch_id' => $generalTrias->id,
            'appointment_date' => '2026-10-26',
            'daily_limit' => 1,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $generalAvailability = $this->actingAs($patient->user)->getJson(route('appointments.availability', [
            'month' => '2026-10',
            'branch_id' => $generalTrias->id,
        ]));
        $otherBranchAvailability = $this->getJson(route('appointments.availability', [
            'month' => '2026-10',
            'branch_id' => $dasmarinas->id,
        ]));

        $generalAvailability->assertOk();
        $otherBranchAvailability->assertOk();
        $this->assertFalse($generalAvailability->json('days')['2026-10-26']);
        $this->assertTrue($generalAvailability->json('full_dates')['2026-10-26']);
        $this->assertTrue($otherBranchAvailability->json('days')['2026-10-26']);

        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $dasmarinas->id,
        ]);
        $this->actingAs($doctor)->post(route('appointments.store'), [
            'branch_id' => $dasmarinas->id,
            'booking_mode' => 'appointment',
            'patient_id' => $patient->id,
            'service_id' => $service->id,
            'appointment_date' => '2026-10-26',
        ])->assertRedirectToRoute('clinic.appointment-records')
            ->assertSessionHas('status', 'Appointment request submitted for front-desk approval.');

        $this->assertDatabaseHas('appointments', [
            'branch_id' => $dasmarinas->id,
            'starts_at' => '2026-10-26 00:00:00',
            'type' => 'appointment',
        ]);
    }

    public function test_branch_specific_service_overrides_are_only_bookable_at_their_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $sharedService = Service::factory()->create([
            'name' => 'Branch Override Cleaning',
            'duration_minutes' => 30,
            'price' => 500,
        ]);
        $dasmarinasService = Service::factory()->create([
            'name' => $sharedService->name,
            'branch_id' => $dasmarinas->id,
            'base_service_id' => $sharedService->id,
            'duration_minutes' => 60,
            'price' => 750,
        ]);

        $this->actingAs($patient->user)
            ->get(route('appointments.index'))
            ->assertSee('value="'.$dasmarinasService->id.'" data-branch-ids="'.$dasmarinas->id.'"', false)
            ->assertSee('value="'.$sharedService->id.'" data-branch-ids="'.$generalTrias->id.','.Branch::query()->where('slug', 'trece')->value('id').'"', false);

        $staff = User::factory()->create(['role' => 'staff']);
        $this->actingAs($staff)->post(route('appointments.store'), [
            'branch_id' => $generalTrias->id,
            'patient_id' => $patient->id,
            'service_id' => $dasmarinasService->id,
        ])->assertSessionHasErrors('service_id');

        $this->post(route('appointments.store'), [
            'branch_id' => $dasmarinas->id,
            'patient_id' => $patient->id,
            'service_id' => $dasmarinasService->id,
        ])->assertRedirectToRoute('clinic.appointment-records')
            ->assertSessionHas('status', 'Walk-in appointment added to the queue.');

        $this->assertDatabaseHas('appointments', [
            'patient_id' => $patient->id,
            'branch_id' => $dasmarinas->id,
            'service_id' => $dasmarinasService->id,
            'starts_at' => '2026-10-21 10:00:00',
            'type' => 'walk_in',
        ]);
        $this->assertDatabaseHas('services', [
            'id' => $sharedService->id,
            'price' => '500.00',
            'branch_id' => null,
        ]);
    }

    public function test_doctors_can_book_patients_from_another_branch_at_any_of_the_three_branches(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $trece = Branch::query()->where('slug', 'trece')->firstOrFail();
        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $dasmarinas->id,
        ]);
        $patient = Patient::factory()
            ->for(User::factory()->create(['role' => 'patient', 'name' => 'Trece Branch Patient']))
            ->create(['branch_id' => $trece->id]);
        $service = Service::factory()->create(['duration_minutes' => 30]);
        $bookingBranches = [$generalTrias, $dasmarinas, $trece];

        $this->actingAs($doctor)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee('Trece Branch Patient')
            ->assertSee('General Trias Branch')
            ->assertSee('Dasmariñas Branch')
            ->assertSee('Trece Branch')
            ->assertSee('name="booking_mode"', false)
            ->assertSee('>Walk-in</option>', false)
            ->assertSee('>Appointment</option>', false);

        foreach ($bookingBranches as $branch) {
            $this->post(route('appointments.store'), [
                'branch_id' => $branch->id,
                'patient_id' => $patient->id,
                'service_id' => $service->id,
                'booking_mode' => 'walk_in',
            ])->assertRedirectToRoute('clinic.appointment-records');

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $patient->id,
                'branch_id' => $branch->id,
                'starts_at' => '2026-10-21 10:00:00',
                'type' => 'walk_in',
                'status' => 'checked_in',
            ]);
        }

        $this->assertDatabaseCount('queue_entries', 3);
    }

    public function test_doctor_can_submit_a_date_only_appointment_at_their_assigned_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $trece = Branch::query()->where('slug', 'trece')->firstOrFail();
        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $trece->id,
        ]);
        $patient = Patient::factory()
            ->for(User::factory()->create(['role' => 'patient', 'name' => 'Same Branch Scheduled Patient']))
            ->create(['branch_id' => $trece->id]);
        $service = Service::factory()->create(['duration_minutes' => 30]);

        $this->actingAs($doctor)
            ->post(route('appointments.store'), [
                'branch_id' => $trece->id,
                'booking_mode' => 'appointment',
                'patient_id' => $patient->id,
                'service_id' => $service->id,
                'appointment_date' => '2026-10-26',
            ])
            ->assertRedirectToRoute('clinic.appointment-records')
            ->assertSessionHas('status', 'Appointment request submitted for front-desk approval.');

        $appointment = Appointment::query()
            ->where('patient_id', $patient->id)
            ->where('type', 'appointment')
            ->firstOrFail();
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'patient_id' => $patient->id,
            'branch_id' => $trece->id,
            'type' => 'appointment',
            'starts_at' => '2026-10-26 00:00:00',
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('queue_entries', [
            'appointment_id' => $appointment->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $doctor->id,
            'action' => 'appointment_scheduled',
            'module' => 'appointments',
        ]);

        $treceStaff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $trece->id,
        ]);
        DB::table('appointment_day_capacities')->insert([
            'branch_id' => $trece->id,
            'appointment_date' => '2026-10-26',
            'daily_limit' => 2,
            'updated_by' => $treceStaff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($treceStaff)
            ->get(route('clinic.appointment-records', [
                'branch_id' => $trece->id,
                'date' => '2026-10-26',
            ]))
            ->assertSee('Pending Appointments')
            ->assertSee('Same Branch Scheduled Patient')
            ->assertSee('id="appointment-'.$appointment->id.'"', false)
            ->assertViewHas('appointmentSections', fn (array $sections): bool => $sections['Pending Appointments']
                ->contains(fn (Appointment $visibleAppointment): bool => $visibleAppointment->is($appointment)));
    }

    public function test_cross_branch_doctor_appointments_wait_for_destination_branch_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $trece = Branch::query()->where('slug', 'trece')->firstOrFail();
        $bookingDoctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => $dasmarinas->id,
        ]);
        $patient = Patient::factory()
            ->for(User::factory()->create(['role' => 'patient', 'name' => 'Cross Branch Scheduled Patient']))
            ->create(['branch_id' => $trece->id]);
        $service = Service::factory()->create(['duration_minutes' => 30]);
        $treceStaff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $trece->id,
        ]);
        DB::table('appointment_day_capacities')->insert([
            'branch_id' => $trece->id,
            'appointment_date' => '2026-10-26',
            'daily_limit' => 2,
            'updated_by' => $treceStaff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($bookingDoctor)
            ->post(route('appointments.store'), [
                'branch_id' => $trece->id,
                'booking_mode' => 'appointment',
                'patient_id' => $patient->id,
                'service_id' => $service->id,
                'appointment_date' => '2026-10-26',
            ])
            ->assertRedirectToRoute('clinic.appointment-records')
            ->assertSessionHas('status', 'Appointment request submitted to the selected branch for approval.');

        $appointment = Appointment::query()
            ->where('patient_id', $patient->id)
            ->where('type', 'appointment')
            ->firstOrFail();
        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'patient_id' => $patient->id,
            'branch_id' => $trece->id,
            'type' => 'appointment',
            'starts_at' => '2026-10-26 00:00:00',
            'status' => 'pending',
        ]);
        $this->assertDatabaseMissing('queue_entries', ['appointment_id' => $appointment->id]);

        $this->actingAs($bookingDoctor)
            ->get(route('clinic.appointment-records'))
            ->assertDontSee('id="appointment-'.$appointment->id.'"', false);

        $this->post(route('appointments.transition', [$appointment, 'approve']))
            ->assertNotFound();

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'pending',
        ]);

        $this->actingAs($treceStaff)
            ->get(route('clinic.appointment-records', [
                'branch_id' => $trece->id,
                'date' => '2026-10-26',
            ]))
            ->assertSee('Pending Appointments')
            ->assertSee('Cross Branch Scheduled Patient')
            ->assertSee(route('appointments.transition', [$appointment, 'approve']), false)
            ->assertSee(route('appointments.transition', [$appointment, 'reject']), false)
            ->assertViewHas('appointmentSections', fn (array $sections): bool => $sections['Pending Appointments']
                ->contains(fn (Appointment $visibleAppointment): bool => $visibleAppointment->is($appointment)));

        $this->post(route('appointments.transition', [$appointment, 'approve']))
            ->assertSessionHas('status', 'Appointment updated to approved.');

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => 'approved',
        ]);
        $this->assertDatabaseMissing('queue_entries', ['appointment_id' => $appointment->id]);
    }

    public function test_doctor_must_choose_a_date_for_a_scheduled_appointment(): void
    {
        $doctor = User::factory()->create([
            'role' => 'doctor',
            'branch_id' => Branch::query()->where('slug', 'trece')->value('id'),
        ]);
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $service = Service::factory()->create();

        $this->actingAs($doctor)
            ->post(route('appointments.store'), [
                'branch_id' => $doctor->branch_id,
                'booking_mode' => 'appointment',
                'patient_id' => $patient->id,
                'service_id' => $service->id,
            ])
            ->assertSessionHasErrors('appointment_date');

        $this->assertDatabaseCount('appointments', 0);
    }

    #[DataProvider('clinicStaffRoles')]
    public function test_admin_and_staff_can_change_branch_only_when_destination_date_has_capacity(string $role): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $user = User::factory()->create(['role' => $role]);
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $service = Service::factory()->create(['duration_minutes' => 30]);
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $dasmarinas = Branch::query()->where('slug', 'dasmarinas')->firstOrFail();
        $trece = Branch::query()->where('slug', 'trece')->firstOrFail();
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $generalTrias->id,
            'starts_at' => '2026-10-26 10:00:00',
            'duration_minutes' => 30,
            'status' => 'pending',
        ]);
        Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $trece->id,
            'starts_at' => '2026-10-26 10:00:00',
            'duration_minutes' => 30,
            'status' => 'approved',
        ]);
        DB::table('appointment_day_capacities')->insert([
            'branch_id' => $trece->id,
            'appointment_date' => '2026-10-26',
            'daily_limit' => 1,
            'updated_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'branch_id' => $dasmarinas->id,
                'appointment_date' => '2026-10-26',
            ])
            ->assertSessionHasNoErrors();

        $appointment->refresh();
        $this->assertSame($dasmarinas->id, $appointment->branch_id);
        $this->assertSame('2026-10-26 00:00:00', $appointment->starts_at->format('Y-m-d H:i:s'));

        $this->patch(route('clinic.appointments.reschedule', $appointment), [
            'branch_id' => $trece->id,
            'appointment_date' => '2026-10-26',
        ])->assertSessionHasErrors([
            'appointment_date' => 'The daily appointment approval limit has been reached for this branch and date. Choose another date.',
        ]);

        $this->assertSame($dasmarinas->id, $appointment->fresh()->branch_id);
    }

    public function test_doctors_cannot_change_an_appointment_branch(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $doctor = User::factory()->create(['role' => 'doctor']);
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $service = Service::factory()->create();
        $generalTrias = Branch::query()->where('slug', 'general-trias')->firstOrFail();
        $trece = Branch::query()->where('slug', 'trece')->firstOrFail();
        $appointment = Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => $generalTrias->id,
            'starts_at' => '2026-10-26 10:00:00',
            'status' => 'approved',
        ]);

        $this->actingAs($doctor)
            ->patch(route('clinic.appointments.reschedule', $appointment), [
                'branch_id' => $trece->id,
                'appointment_date' => '2026-10-26',
            ])
            ->assertForbidden();

        $this->assertSame($generalTrias->id, $appointment->fresh()->branch_id);
        $this->assertSame('2026-10-26 10:00:00', $appointment->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_appointment_form_displays_branch_choices_and_legacy_assignment_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = Patient::factory()->create();
        $service = Service::factory()->create();
        Appointment::factory()->for($patient)->for($service)->create([
            'branch_id' => null,
            'starts_at' => now()->addDays(3)->setTime(10, 0),
        ]);

        $this->actingAs($admin)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee('General Trias Branch')
            ->assertSee('Dasmariñas Branch')
            ->assertSee('Trece Branch')
            ->assertSee('name="branch_id"', false);

        $this->get(route('clinic.appointment-records'))
            ->assertSee('Not Assigned');
    }

    public function test_booking_rejects_a_branch_that_does_not_exist(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21 09:00:00', config('clinic.timezone')));
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->for(User::factory()->create(['role' => 'patient']))->create();
        $service = Service::factory()->create();

        $this->actingAs($staff)
            ->post(route('appointments.store'), [
                'branch_id' => 999999,
                'patient_id' => $patient->id,
                'service_id' => $service->id,
            ])
            ->assertSessionHasErrors('branch_id');

        $this->assertDatabaseCount('appointments', 0);
    }
}
