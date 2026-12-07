<?php

namespace Tests\Feature;

use App\Models\Appointment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TenantTestCase;

class BookingTest extends TenantTestCase
{
    use RefreshDatabase;

    public function test_guest_can_book_an_available_slot(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $this->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $service->id,
            'scheduled_date' => $date,
            'start_time' => '10:00',
            'customer_name' => 'Fulano da Silva',
            'customer_phone' => '(11) 99999-0000',
        ])->assertRedirect();

        $appointment = Appointment::withoutGlobalScope('tenant')->first();

        $this->assertNotNull($appointment);
        $this->assertSame($tenant->id, $appointment->tenant_id);
        $this->assertSame('10:00:00', $appointment->start_time);
        $this->assertSame('10:30:00', $appointment->end_time);
    }

    public function test_multi_slot_service_blocks_consecutive_slots(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant, 2);
        $date = $this->nextWeekday();

        $this->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $service->id,
            'scheduled_date' => $date,
            'start_time' => '10:00',
            'customer_name' => 'Fulano da Silva',
            'customer_phone' => '(11) 99999-0000',
        ])->assertRedirect();

        $appointment = Appointment::withoutGlobalScope('tenant')->first();
        $this->assertSame('11:00:00', $appointment->end_time);

        $response = $this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date={$date}"));
        $slots = collect($response->json('slots'))->keyBy('time');

        $this->assertFalse($slots['10:00']['available']);
        $this->assertFalse($slots['10:30']['available']);
        $this->assertTrue($slots['11:00']['available']);
    }

    public function test_double_booking_is_rejected(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $payload = [
            'service_id' => $service->id,
            'scheduled_date' => $date,
            'start_time' => '10:00',
            'customer_name' => 'Fulano da Silva',
            'customer_phone' => '(11) 99999-0000',
        ];

        $this->post($this->tenantUrl($tenant, '/agendar'), $payload)->assertRedirect();

        $this->from($this->tenantUrl($tenant))
            ->post($this->tenantUrl($tenant, '/agendar'), $payload)
            ->assertSessionHasErrors('start_time');

        $this->assertSame(1, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_slot_outside_business_hours_is_rejected(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $this->from($this->tenantUrl($tenant))
            ->post($this->tenantUrl($tenant, '/agendar'), [
                'service_id' => $service->id,
                'scheduled_date' => $date,
                'start_time' => '20:00',
                'customer_name' => 'Fulano da Silva',
                'customer_phone' => '(11) 99999-0000',
            ])
            ->assertSessionHasErrors('start_time');

        $this->assertSame(0, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_service_from_another_tenant_cannot_be_booked(): void
    {
        $tenant = $this->makeTenant();
        $other = $this->makeTenant(['slug' => 'manicure']);
        $foreignService = $this->makeService($other);

        $this->from($this->tenantUrl($tenant))
            ->post($this->tenantUrl($tenant, '/agendar'), [
                'service_id' => $foreignService->id,
                'scheduled_date' => $this->nextWeekday(),
                'start_time' => '10:00',
                'customer_name' => 'Fulano da Silva',
                'customer_phone' => '(11) 99999-0000',
            ])
            ->assertNotFound();

        $this->assertSame(0, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_confirmation_page_shows_appointment_code(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant);

        $this->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $service->id,
            'scheduled_date' => $this->nextWeekday(),
            'start_time' => '10:00',
            'customer_name' => 'Fulano da Silva',
            'customer_phone' => '(11) 99999-0000',
        ]);

        $appointment = Appointment::withoutGlobalScope('tenant')->first();

        $this->get($this->tenantUrl($tenant, '/agendamento/'.$appointment->code))
            ->assertOk()
            ->assertSee($appointment->code, false);
    }
}
