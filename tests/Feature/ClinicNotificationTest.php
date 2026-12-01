<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\DentalRecord;
use App\Models\Patient;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ClinicActivityNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClinicNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_booking_creates_one_database_notification_for_each_active_clinic_user(): void
    {
        $this->travelTo('2026-10-07 08:00:00');
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);
        $inactiveStaff = User::factory()->create(['role' => 'staff', 'is_active' => false]);
        $patient = Patient::factory()->for(User::factory()->state([
            'name' => 'Jamie Patient',
            'role' => 'patient',
        ]))->create();
        $service = Service::factory()->create();

        $response = $this->actingAs($patient->user)->post(route('appointments.store'), [
            'branch_id' => Branch::query()->where('slug', 'general-trias')->firstOrFail()->id,
            'service_id' => $service->id,
            'appointment_date' => '2026-10-08',
            'appointment_time' => '14:00',
            'payment_method' => 'gcash',
            'payment_proof' => UploadedFile::fake()->image('receipt.png'),
        ]);

        $response->assertRedirectToRoute('appointments.index');
        $appointment = Appointment::firstOrFail();
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $admin->id)->count());
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $staff->id)->count());
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $inactiveStaff->id)->count());
        $notification = $admin->notifications()->firstOrFail();
        $this->assertNull($notification->read_at);
        $this->assertSame('New Appointment Booked', $notification->data['title']);
        $this->assertSame(
            'Jamie Patient booked an appointment for October 8, 2026 at 2:00 PM.',
            $notification->data['message'],
        );
        $this->assertSame('appointment', $notification->data['related_type']);
        $this->assertSame($appointment->id, $notification->data['related_id']);
        $this->assertStringContainsString('#appointment-'.$appointment->id, $notification->data['url']);
        $this->assertStringStartsWith(route('clinic.appointment-records', [], false), $notification->data['url']);
    }

    public function test_patient_cancellation_notifies_staff_with_the_original_appointment_time(): void
    {
        $this->travelTo('2026-10-07 08:00:00');
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->for(User::factory()->state([
            'name' => 'Jamie Patient',
            'role' => 'patient',
        ]))->create();
        $appointment = Appointment::factory()
            ->for($patient)
            ->create([
                'starts_at' => Carbon::parse('2026-10-08 14:00:00'),
                'status' => 'pending',
            ]);

        $response = $this->actingAs($patient->user)->post(route('appointments.transition', [
            $appointment,
            'cancel',
        ]));

        $response->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $appointment->fresh()->status);
        $notification = $staff->notifications()->firstOrFail();
        $this->assertSame('Appointment Cancelled', $notification->data['title']);
        $this->assertSame(
            'Jamie Patient cancelled their appointment scheduled for October 8, 2026 at 2:00 PM.',
            $notification->data['message'],
        );
        $this->assertDatabaseCount('sms_logs', 0);
    }

    public function test_appointment_approval_and_rejection_are_the_only_sms_types_sent(): void
    {
        $this->travelTo('2026-10-07 08:00:00');
        Config::set('services.clinic_sms.endpoint', 'https://sms.example.test/send');
        Config::set('services.clinic_sms.token', 'test-token');
        Http::fake(['sms.example.test/*' => Http::response(['ok' => true], 200)]);

        $staff = User::factory()->create(['role' => 'staff']);
        $approvedPatient = Patient::factory()->for(User::factory()->state([
            'role' => 'patient',
            'phone' => '09170000001',
        ]))->create();
        $rejectedPatient = Patient::factory()->for(User::factory()->state([
            'role' => 'patient',
            'phone' => '09170000002',
        ]))->create();
        $approvedAppointment = Appointment::factory()->for($approvedPatient)->create([
            'starts_at' => Carbon::parse('2026-10-08 14:00:00'),
            'status' => 'pending',
        ]);
        $rejectedAppointment = Appointment::factory()->for($rejectedPatient)->create([
            'starts_at' => Carbon::parse('2026-10-08 15:00:00'),
            'status' => 'pending',
        ]);

        $this->actingAs($staff)
            ->post(route('appointments.transition', [$approvedAppointment, 'approve']))
            ->assertSessionHasNoErrors();
        $this->post(route('appointments.transition', [$rejectedAppointment, 'reject']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sms_logs', [
            'appointment_id' => $approvedAppointment->id,
            'type' => 'appointment_approve',
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('sms_logs', [
            'appointment_id' => $rejectedAppointment->id,
            'type' => 'appointment_reject',
            'status' => 'sent',
        ]);
        $this->assertDatabaseCount('sms_logs', 2);
        Http::assertSentCount(2);
    }

    public function test_staff_action_notifies_other_clinic_users_and_opening_marks_only_the_recipient_notification_read(): void
    {
        $this->travelTo('2026-10-07 08:00:00');
        $actor = User::factory()->create(['role' => 'admin']);
        $recipient = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->for(User::factory()->state([
            'name' => 'Jamie Patient',
            'role' => 'patient',
        ]))->create();
        $appointment = Appointment::factory()
            ->for($patient)
            ->create([
                'starts_at' => Carbon::parse('2026-10-08 14:00:00'),
                'status' => 'pending',
            ]);

        $this->actingAs($actor)
            ->post(route('appointments.transition', [$appointment, 'approve']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $actor->notifications()->count());
        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame('Appointment Approved', $notification->data['title']);

        $this->actingAs($recipient)
            ->post(route('clinic.notifications.open', $notification->id))
            ->assertRedirect(route('clinic.appointment-records', [
                'appointment_id' => $appointment->id,
            ], false).'#appointment-'.$appointment->id);

        $this->assertNotNull($notification->fresh()->read_at);
        $this->assertSame(0, $recipient->unreadNotifications()->count());
    }

    public function test_opening_appointment_notification_uses_its_exact_record_and_drops_stale_filters(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $otherAppointment = Appointment::factory()->for($patient)->create(['status' => 'pending']);
        $appointment = Appointment::factory()->for($patient)->create(['status' => 'approved']);
        $notification = new ClinicActivityNotification(
            'appointment.approved',
            'Appointment Approved',
            'An appointment was approved.',
            route('clinic.appointment-records', [
                'appointment_id' => $otherAppointment->id,
                'status' => 'pending',
            ], false).'#appointment-'.$otherAppointment->id,
            'appointment',
            $appointment->id,
        );
        $staff->notify($notification);
        $savedNotification = $staff->notifications()->firstOrFail();
        $expectedUrl = route('clinic.appointment-records', [
            'appointment_id' => $appointment->id,
        ], false).'#appointment-'.$appointment->id;

        $this->actingAs($staff)
            ->postJson(route('clinic.notifications.open', $savedNotification->id))
            ->assertOk()
            ->assertJsonPath('redirect_url', $expectedUrl);

        $response = $this->get(route('clinic.appointment-records', ['appointment_id' => $appointment->id]));
        $response->assertSee('id="appointment-'.$appointment->id.'"', false)
            ->assertDontSee('id="appointment-'.$otherAppointment->id.'"', false);
        $appointmentRowStart = strpos($response->getContent(), 'id="appointment-'.$appointment->id.'"');
        $appointmentRowEnd = strpos($response->getContent(), '</tr>', $appointmentRowStart);
        $this->assertNotFalse($appointmentRowStart);
        $this->assertNotFalse($appointmentRowEnd);
        $this->assertStringContainsString(
            'aria-current="true"',
            substr($response->getContent(), $appointmentRowStart, $appointmentRowEnd - $appointmentRowStart),
        );
    }

    public function test_opening_bill_notification_selects_the_exact_bill_for_a_patient_with_multiple_bills(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $otherBill = Bill::factory()->for($patient)->create();
        $bill = Bill::factory()->for($patient)->create();
        $notification = new ClinicActivityNotification(
            'billing.payment_recorded',
            'Payment Recorded',
            'A payment was recorded.',
            route('clinic.billing.index', ['bill' => $otherBill->id], false).'#bill-'.$otherBill->id,
            'bill',
            $bill->id,
        );
        $staff->notify($notification);
        $savedNotification = $staff->notifications()->firstOrFail();
        $expectedUrl = route('clinic.billing.index', ['bill' => $bill->id], false).'#bill-'.$bill->id;

        $this->actingAs($staff)
            ->postJson(route('clinic.notifications.open', $savedNotification->id))
            ->assertOk()
            ->assertJsonPath('redirect_url', $expectedUrl);

        $this->get(route('clinic.billing.index', ['bill' => $bill->id]))
            ->assertSee('id="bill-'.$bill->id.'" class="selected-bill"', false)
            ->assertDontSee('id="bill-'.$otherBill->id.'" class="selected-bill"', false);
    }

    public function test_opening_dental_record_notification_highlights_the_exact_record_on_its_patient_profile(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $otherRecord = DentalRecord::factory()->for($patient)->create();
        $record = DentalRecord::factory()->for($patient)->create();
        $notification = new ClinicActivityNotification(
            'patient.dental_record_created',
            'Dental Record Created',
            'A dental record was created.',
            route('clinic.patients.show', $patient, false),
            'dental_record',
            $record->id,
        );
        $staff->notify($notification);
        $savedNotification = $staff->notifications()->firstOrFail();
        $expectedUrl = route('clinic.patients.show', [
            'patient' => $patient->id,
            'record' => $record->id,
        ], false).'#dental-record-'.$record->id;

        $this->actingAs($staff)
            ->postJson(route('clinic.notifications.open', $savedNotification->id))
            ->assertOk()
            ->assertJsonPath('redirect_url', $expectedUrl);

        $response = $this->get(route('clinic.patients.show', [
            'patient' => $patient->id,
            'record' => $record->id,
        ]));
        $html = $response->getContent();
        $recordStart = strpos($html, 'id="dental-record-'.$record->id.'"');
        $recordEnd = strpos($html, '</article>', $recordStart);
        $this->assertNotFalse($recordStart);
        $this->assertNotFalse($recordEnd);
        $this->assertStringContainsString('aria-current="true"', substr($html, $recordStart, $recordEnd - $recordStart));
        $this->assertStringNotContainsString('aria-current="true"', substr(
            $html,
            strpos($html, 'id="dental-record-'.$otherRecord->id.'"'),
            strpos($html, '</article>', strpos($html, 'id="dental-record-'.$otherRecord->id.'"'))
                - strpos($html, 'id="dental-record-'.$otherRecord->id.'"'),
        ));
    }

    public function test_patient_profile_rejects_a_dental_record_highlight_owned_by_another_patient(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $otherPatient = Patient::factory()->create();
        $otherRecord = DentalRecord::factory()->for($otherPatient)->create();

        $this->actingAs($staff)
            ->get(route('clinic.patients.show', [
                'patient' => $patient->id,
                'record' => $otherRecord->id,
            ]))
            ->assertNotFound();
    }

    public function test_missing_related_record_does_not_follow_the_stored_notification_url(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $appointment = Appointment::factory()->for($patient)->create();
        $notification = new ClinicActivityNotification(
            'appointment.approved',
            'Appointment Approved',
            'An appointment was approved.',
            route('clinic.appointment-records', ['appointment_id' => $appointment->id], false),
            'appointment',
            999999,
        );
        $staff->notify($notification);
        $savedNotification = $staff->notifications()->firstOrFail();

        $this->actingAs($staff)
            ->postJson(route('clinic.notifications.open', $savedNotification->id))
            ->assertOk()
            ->assertJsonPath('redirect_url', route('clinic.appointment-records', [], false));
    }

    public function test_staff_notification_endpoints_are_role_protected_and_scoped_to_the_authenticated_user(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = User::factory()->create(['role' => 'patient']);
        $notification = new ClinicActivityNotification(
            'appointment.booked',
            'New Appointment Booked',
            'A patient booked an appointment.',
            route('appointments.index', [], false),
            'appointment',
            1,
        );
        $admin->notify($notification);
        $staff->notify($notification);
        $adminNotification = $admin->notifications()->firstOrFail();

        $this->getJson(route('clinic.notifications.index'))
            ->assertUnauthorized();

        $this->actingAs($patient)
            ->getJson(route('clinic.notifications.index'))
            ->assertForbidden();

        $staffResponse = $this->actingAs($staff)
            ->getJson(route('clinic.notifications.index'));
        $staffResponse->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'notifications');

        $this->actingAs($staff)
            ->postJson(route('clinic.notifications.open', $adminNotification->id))
            ->assertNotFound();
        $this->assertNull($adminNotification->fresh()->read_at);

        $this->actingAs($admin)
            ->postJson(route('clinic.notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);
        $this->assertSame(0, $admin->unreadNotifications()->count());
        $this->assertSame(1, $staff->unreadNotifications()->count());
    }

    public function test_notification_bell_is_rendered_for_admin_and_staff_but_not_patients(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertSee('data-clinic-notifications', false);

        $this->actingAs($staff)
            ->get(route('dashboard'))
            ->assertSee('data-clinic-notifications', false);

        $this->actingAs($patient->user)
            ->get(route('dashboard'))
            ->assertDontSee('data-clinic-notifications', false);
    }

    public function test_recording_a_payment_notifies_other_clinic_users_with_a_bill_link(): void
    {
        Config::set('services.clinic_sms.endpoint', null);
        Config::set('services.clinic_sms.token', null);
        Http::preventStrayRequests();

        $actor = User::factory()->create(['role' => 'admin']);
        $recipient = User::factory()->create(['role' => 'staff']);
        $patient = Patient::factory()->create();
        $appointment = Appointment::factory()->for($patient)->create();
        $bill = Bill::factory()->create([
            'patient_id' => $patient->id,
            'appointment_id' => $appointment->id,
            'created_by' => $actor->id,
            'total' => 500,
            'subtotal' => 500,
        ]);

        $response = $this->actingAs($actor)->post(route('clinic.payments.store', $bill), [
            'method' => 'cash',
            'amount' => '500.00',
            'applied_amount' => '500.00',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('payments', [
            'bill_id' => $bill->id,
            'applied_amount' => '500.00',
        ]);
        $this->assertSame(0, $actor->notifications()->count());
        $notification = $recipient->notifications()->firstOrFail();
        $this->assertSame('Payment Recorded', $notification->data['title']);
        $this->assertStringContainsString('₱500.00', $notification->data['message']);
        $this->assertStringContainsString('bill='.$bill->id, $notification->data['url']);
    }
}
