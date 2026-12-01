<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppointmentAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_page_uses_date_only_appointment_selection(): void
    {
        $patient = Patient::factory()
            ->for(User::factory()->create(['role' => 'patient']))
            ->create();

        $this->actingAs($patient->user)
            ->get(route('appointments.index'))
            ->assertSee('Choose an available clinic date. Appointment requests do not reserve a time slot.')
            ->assertSee('name="appointment_date"', false)
            ->assertDontSee('name="appointment_time"', false)
            ->assertDontSee('name="starts_at"', false);
    }

    public function test_follow_up_time_options_are_separate_from_daily_appointment_bookings(): void
    {
        $this->travelTo(Carbon::parse('2026-10-04 08:00:00', config('clinic.timezone')));
        $branch = Branch::factory()->create();
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $branch->id,
        ]);
        $patient = Patient::factory()
            ->for(User::factory()->create(['role' => 'patient']))
            ->create();
        $dateOnlyAppointment = Appointment::factory()
            ->for($patient)
            ->for($branch)
            ->create([
                'starts_at' => '2026-10-05 00:00:00',
                'duration_minutes' => 30,
                'status' => 'approved',
            ]);
        DB::table('appointment_day_capacities')->insert([
            'branch_id' => $branch->id,
            'appointment_date' => '2026-10-05',
            'daily_limit' => 1,
            'updated_by' => $staff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $sourceWalkInAppointment = Appointment::factory()
            ->for($patient)
            ->for($branch)
            ->create([
                'type' => 'walk_in',
                'starts_at' => '2026-10-04 10:00:00',
                'duration_minutes' => 30,
                'status' => 'in_consultation',
            ]);
        Appointment::factory()
            ->for($patient)
            ->for($branch)
            ->create([
                'type' => 'walk_in',
                'starts_at' => '2026-10-05 13:00:00',
                'duration_minutes' => 30,
                'status' => 'checked_in',
            ]);

        $this->actingAs($staff)
            ->getJson(route('clinic.follow-up-times', [
                'date' => '2026-10-05',
                'branch_id' => $branch->id,
                'exclude_appointment_id' => $sourceWalkInAppointment->id,
            ]))
            ->assertJsonPath('date', '2026-10-05')
            ->assertJsonPath('times', [
                '10:00',
                '11:00',
                '14:00',
                '15:00',
                '16:00',
            ]);

        $this->assertDatabaseCount('appointments', 3);
        $this->assertDatabaseHas('appointments', [
            'id' => $dateOnlyAppointment->id,
            'starts_at' => '2026-10-05 00:00:00',
        ]);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    #[DataProvider('datesWithoutFollowUpTimes')]
    public function test_follow_up_time_options_are_empty_on_closed_dates(string $date): void
    {
        $this->travelTo(Carbon::parse('2026-10-04 08:00:00', config('clinic.timezone')));
        $branch = Branch::factory()->create();
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $branch->id,
        ]);

        $this->actingAs($staff)
            ->getJson(route('clinic.follow-up-times', [
                'date' => $date,
                'branch_id' => $branch->id,
            ]))
            ->assertJsonPath('times', []);
    }

    public static function datesWithoutFollowUpTimes(): array
    {
        return [
            'Sunday' => ['2026-10-11'],
            'holiday' => ['2026-12-08'],
        ];
    }

    public function test_patients_cannot_read_clinic_follow_up_times(): void
    {
        $patient = User::factory()->create(['role' => 'patient']);
        $branch = Branch::factory()->create();

        $this->actingAs($patient)
            ->getJson(route('clinic.follow-up-times', [
                'date' => '2026-10-05',
                'branch_id' => $branch->id,
            ]))
            ->assertForbidden();
    }

    public function test_staff_cannot_read_follow_up_times_for_another_branch(): void
    {
        $assignedBranch = Branch::factory()->create();
        $otherBranch = Branch::factory()->create();
        $staff = User::factory()->create([
            'role' => 'staff',
            'branch_id' => $assignedBranch->id,
        ]);

        $this->actingAs($staff)
            ->getJson(route('clinic.follow-up-times', [
                'date' => '2026-10-05',
                'branch_id' => $otherBranch->id,
            ]))
            ->assertNotFound();
    }

    public function test_appointment_availability_block_management_page_is_removed(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)
            ->get('/clinic/appointment-availability')
            ->assertNotFound();

        $this->assertFalse(Schema::hasTable('appointment_availability_blocks'));
        $this->assertTrue(Schema::hasTable('archived_appointment_availability_blocks'));
    }
}
