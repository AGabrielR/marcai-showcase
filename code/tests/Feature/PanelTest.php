<?php

namespace Tests\Feature;

use App\Models\BusinessHour;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TenantTestCase;

class PanelTest extends TenantTestCase
{
    use RefreshDatabase;

    public function test_owner_sees_only_its_own_services(): void
    {
        $tenant = $this->makeTenant();
        $other = $this->makeTenant(['slug' => 'manicure']);

        $mine = $this->makeService($tenant, 1, ['name' => 'Corte Masculino']);
        $theirs = $this->makeService($other, 1, ['name' => 'Alongamento em Gel']);

        $this->actingAs($this->makeOwner($tenant))
            ->get($this->tenantUrl($tenant, '/painel/servicos'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Panel/Services/Index')
                ->has('services', 1)
                ->where('services.0.name', $mine->name));

        $this->assertNotSame($mine->id, $theirs->id);
    }

    public function test_owner_cannot_edit_service_from_another_tenant(): void
    {
        $tenant = $this->makeTenant();
        $other = $this->makeTenant(['slug' => 'manicure']);
        $foreign = $this->makeService($other);

        $this->actingAs($this->makeOwner($tenant))
            ->get($this->tenantUrl($tenant, "/painel/servicos/{$foreign->id}/editar"))
            ->assertNotFound();
    }

    public function test_owner_can_create_service_with_multiple_slots(): void
    {
        $tenant = $this->makeTenant();

        $this->actingAs($this->makeOwner($tenant))
            ->post($this->tenantUrl($tenant, '/painel/servicos'), [
                'name' => 'Cabelo e Barba',
                'description' => 'Combo completo',
                'price' => 70,
                'slots' => 2,
                'color' => '#F97316',
                'active' => true,
                'sort_order' => 0,
            ])
            ->assertRedirect(route('panel.services.index'));

        $service = Service::withoutGlobalScope('tenant')->first();

        $this->assertSame('cabelo-e-barba', $service->slug);
        $this->assertSame(2, $service->slots);
        $this->assertSame($tenant->id, $service->tenant_id);
    }

    public function test_owner_can_sync_business_hours(): void
    {
        $tenant = $this->makeTenant();

        $days = collect(range(0, 6))->map(fn (int $weekday) => [
            'weekday' => $weekday,
            'active' => in_array($weekday, [1, 2], true),
            'ranges' => [
                ['opens_at' => '08:00', 'closes_at' => '12:00'],
                ['opens_at' => '14:00', 'closes_at' => '19:00'],
            ],
        ])->all();

        $this->actingAs($this->makeOwner($tenant))
            ->put($this->tenantUrl($tenant, '/painel/configuracoes/horarios'), ['days' => $days])
            ->assertRedirect();

        $hours = BusinessHour::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->get();

        $this->assertCount(4, $hours);
        $this->assertEqualsCanonicalizing([1, 1, 2, 2], $hours->pluck('weekday.value')->all());
    }

    public function test_closing_before_opening_is_rejected(): void
    {
        $tenant = $this->makeTenant();

        $this->actingAs($this->makeOwner($tenant))
            ->from($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->put($this->tenantUrl($tenant, '/painel/configuracoes/horarios'), [
                'days' => [[
                    'weekday' => 1,
                    'active' => true,
                    'ranges' => [['opens_at' => '18:00', 'closes_at' => '09:00']],
                ]],
            ])
            ->assertSessionHasErrors('days.0.ranges.0.closes_at');
    }

    public function test_changing_interval_updates_available_slots(): void
    {
        $tenant = $this->makeTenant();
        $service = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $this->actingAs($this->makeOwner($tenant))
            ->put($this->tenantUrl($tenant, '/painel/configuracoes'), [
                'slot_interval_minutes' => 60,
                'min_notice_minutes' => 0,
                'max_advance_days' => 30,
                'reminder_minutes_before' => 20,
                'whatsapp_template' => 'Olá {cliente}!',
                'timezone' => 'America/Sao_Paulo',
            ])
            ->assertRedirect();

        $slots = $this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date={$date}"))
            ->json('slots');

        $this->assertSame(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'], array_column($slots, 'time'));
    }

    public function test_reminder_lead_time_is_saved(): void
    {
        $tenant = $this->makeTenant();

        $this->actingAs($this->makeOwner($tenant))
            ->put($this->tenantUrl($tenant, '/painel/configuracoes'), [
                'slot_interval_minutes' => 30,
                'min_notice_minutes' => 0,
                'max_advance_days' => 30,
                'reminder_minutes_before' => 45,
                'whatsapp_template' => 'Olá {cliente}!',
                'timezone' => 'America/Sao_Paulo',
            ])
            ->assertRedirect();

        $this->assertSame(45, $tenant->fresh()->reminder_minutes_before);
    }

    public function test_guest_cannot_access_panel(): void
    {
        $tenant = $this->makeTenant();

        $this->get($this->tenantUrl($tenant, '/painel/dashboard'))
            ->assertRedirect(route('login'));
    }
}
