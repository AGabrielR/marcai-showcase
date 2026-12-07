<?php

namespace Tests\Feature;

use App\Enums\BookingWindow;
use App\Enums\TenantMode;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\WebPushService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TenantTestCase;

class BookingReleaseTest extends TenantTestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();

        parent::tearDown();
    }

    protected function at(string $moment): void
    {
        $now = CarbonImmutable::parse($moment, 'America/Sao_Paulo');
        CarbonImmutable::setTestNow($now);
        \Illuminate\Support\Carbon::setTestNow($now);
    }

    protected function monthly(array $attributes = []): Tenant
    {
        return $this->makeTenant(array_merge([
            'timezone' => 'America/Sao_Paulo',
            'booking_window' => BookingWindow::Mensal,
            'release_day' => 20,
            'release_time' => '09:00',
            'release_confirmation' => false,
        ], $attributes));
    }

    protected function calendar(Tenant $tenant, int $serviceId): Collection
    {
        return collect($this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$serviceId}&date=".CarbonImmutable::now('America/Sao_Paulo')->toDateString()))->json('calendar'))->keyBy('date');
    }

    protected function book(Tenant $tenant, int $serviceId, string $date)
    {
        return $this->from($this->tenantUrl($tenant))->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $serviceId,
            'scheduled_date' => $date,
            'start_time' => '10:00',
            'customer_name' => 'Cliente da Silva',
            'customer_phone' => '(11) 98888-7777',
        ]);
    }

    public function test_before_the_release_day_next_month_shows_closed_with_the_opening_date(): void
    {
        $this->at('2026-11-10 10:00');
        $tenant = $this->monthly();
        $service = $this->makeService($tenant);

        $response = $this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date=2026-11-25"));
        $calendar = collect($response->json('calendar'))->keyBy('date');

        $this->assertSame('Agenda de dezembro abre dia 20/11 às 09:00', $response->json('notice'));
        $this->assertGreaterThan(0, $calendar['2026-11-30']['available_count']);
        $this->assertSame(0, $calendar['2026-12-15']['available_count']);
        $this->assertTrue($calendar['2026-12-15']['closed']);
        $this->assertArrayNotHasKey('2027-01-02', $calendar->all());

        $this->get($this->tenantUrl($tenant))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('bookingNotice', 'Agenda de dezembro abre dia 20/11 às 09:00'));
    }

    public function test_the_release_follows_the_business_clock_and_the_notice_shows_the_visitor_clock(): void
    {
        $this->at('2026-11-20 09:59');
        $tenant = $this->monthly(['timezone' => 'America/Manaus']);
        $service = $this->makeService($tenant);

        $url = $this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date=2026-11-25");
        $closed = collect($this->getJson($url)->json('calendar'))->keyBy('date');
        $this->assertTrue($closed['2026-12-07']['closed']);

        $this->assertSame('Agenda de dezembro abre dia 20/11 às 09:00', $this->getJson($url)->json('notice'));
        $this->assertSame('Agenda de dezembro abre dia 20/11 às 10:00', $this->withCredentials()->withUnencryptedCookie('marcai_tz', 'America/Sao_Paulo')->getJson($url)->json('notice'));

        $this->at('2026-11-20 10:00');
        $this->assertFalse(collect($this->getJson($url)->json('calendar'))->keyBy('date')['2026-12-07']['closed']);
    }

    public function test_settings_say_which_clock_the_opening_time_follows(): void
    {
        $tenant = $this->monthly(['timezone' => 'America/Manaus']);

        $this->actingAs($this->makeOwner($tenant))->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('bookingRelease.timezone_label', 'horário de Manaus')
                ->where('bookingRelease.other_clock', false));

        $this->withUnencryptedCookie('marcai_tz', 'America/Sao_Paulo')->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('bookingRelease.other_clock', true));
    }

    public function test_a_closed_month_cannot_be_booked_even_by_posting_directly(): void
    {
        $this->at('2026-11-10 10:00');
        $tenant = $this->monthly();
        $service = $this->makeService($tenant);

        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasErrors(['scheduled_date' => 'Agenda de dezembro abre dia 20/11 às 09:00']);
        $this->book($tenant, $service->id, '2026-11-24')->assertSessionHasNoErrors();

        $slots = collect($this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date=2026-12-07"))->json('slots'));
        $this->assertTrue($slots->isNotEmpty());
        $this->assertFalse($slots->contains('available', true));
    }

    public function test_on_the_release_day_and_time_next_month_opens_by_itself(): void
    {
        $this->at('2026-11-20 08:59');
        $tenant = $this->monthly();
        $service = $this->makeService($tenant);

        $this->assertSame(0, $this->calendar($tenant, $service->id)['2026-12-07']['available_count']);

        $this->at('2026-11-20 09:00');
        $calendar = $this->calendar($tenant, $service->id);

        $this->assertGreaterThan(0, $calendar['2026-12-07']['available_count']);
        $this->assertTrue($calendar['2027-01-05']['closed']);
        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasNoErrors();
    }

    public function test_with_confirmation_the_month_waits_for_the_owner(): void
    {
        $this->at('2026-11-25 10:00');
        $tenant = $this->monthly(['release_confirmation' => true]);
        $service = $this->makeService($tenant);
        $owner = $this->makeOwner($tenant);

        $response = $this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date=2026-11-25"));
        $this->assertSame('Agenda de dezembro ainda fechada', $response->json('notice'));
        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasErrors('scheduled_date');

        $this->actingAs($owner)->post($this->tenantUrl($tenant, '/painel/configuracoes/abrir-agenda'))->assertSessionHasNoErrors();

        $this->assertSame('2026-12-01', $tenant->fresh()->released_month->toDateString());
        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasNoErrors();
    }

    public function test_the_owner_can_open_next_month_early_and_staff_cannot(): void
    {
        $this->at('2026-11-05 10:00');
        $tenant = $this->monthly();
        $service = $this->makeService($tenant);
        $staff = $this->makeOwner($tenant, ['role' => \App\Enums\UserRole::Funcionario]);

        $this->actingAs($staff)->post($this->tenantUrl($tenant, '/painel/configuracoes/abrir-agenda'))->assertForbidden();
        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasErrors('scheduled_date');

        $this->actingAs($this->makeOwner($tenant))->post($this->tenantUrl($tenant, '/painel/configuracoes/abrir-agenda'));
        auth()->logout();

        $this->book($tenant, $service->id, '2026-12-07')->assertSessionHasNoErrors();
    }

    public function test_the_owner_gets_one_push_on_the_release_day_when_confirmation_is_on(): void
    {
        $this->at('2026-11-20 09:05');
        $waiting = $this->monthly(['release_confirmation' => true]);
        $this->monthly(['slug' => 'automatica']);
        $this->monthly(['slug' => 'aberta', 'release_confirmation' => true, 'released_month' => '2026-12-01']);

        $push = Mockery::mock(WebPushService::class);
        $push->shouldReceive('sendToOwners')
            ->once()
            ->withArgs(fn (Tenant $tenant, array $payload) => $tenant->is($waiting)
                && $payload['title'] === 'Abrir a agenda de dezembro?'
                && str_ends_with($payload['url'], '/painel/configuracoes?aba=schedule'))
            ->andReturn(1);
        $this->app->instance(WebPushService::class, $push);

        $this->artisan('marcai:abrir-agenda')->assertSuccessful();
        $this->artisan('marcai:abrir-agenda')->assertSuccessful();
    }

    public function test_the_moving_window_is_also_enforced_on_the_server(): void
    {
        $this->at('2026-11-10 10:00');
        $tenant = $this->makeTenant(['timezone' => 'America/Sao_Paulo', 'max_advance_days' => 10]);
        $service = $this->makeService($tenant);

        $this->assertCount(10, $this->calendar($tenant, $service->id));
        $this->book($tenant, $service->id, '2026-11-25')->assertSessionHasErrors('scheduled_date');
        $this->book($tenant, $service->id, '2026-11-19')->assertSessionHasNoErrors();
    }

    public function test_the_panel_can_still_book_a_closed_month(): void
    {
        $this->at('2026-11-10 10:00');
        $tenant = $this->monthly();
        $service = $this->makeService($tenant);

        $this->actingAs($this->makeOwner($tenant))->post($this->tenantUrl($tenant, '/painel/agendamentos'), [
            'service_id' => $service->id,
            'scheduled_date' => '2026-12-07',
            'start_time' => '10:00',
            'customer_name' => 'Cliente fixo',
            'customer_phone' => '(11) 97777-0000',
            'frequency' => 1,
            'occurrences' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_orders_follow_the_same_release(): void
    {
        $this->at('2026-11-10 10:00');
        $tenant = $this->monthly(['mode' => TenantMode::Produtos]);
        $product = $this->makeService($tenant, 1, ['name' => 'Bolo', 'price' => 50]);

        $this->from($this->tenantUrl($tenant))->post($this->tenantUrl($tenant, '/pedido'), [
            'items' => [['service_id' => $product->id, 'quantity' => 1]],
            'scheduled_date' => '2026-12-07',
            'start_time' => '10:00',
            'fulfillment' => 1,
            'customer_name' => 'Cliente da Silva',
            'customer_phone' => '(11) 98888-7777',
        ])->assertSessionHasErrors('scheduled_date');
    }

    public function test_the_owner_saves_how_the_agenda_opens(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->makeOwner($tenant);
        $base = [
            'slot_interval_minutes' => 30,
            'min_notice_minutes' => 0,
            'max_advance_days' => 60,
            'reminder_minutes_before' => 60,
            'whatsapp_template' => 'Oi {nome}',
            'timezone' => 'America/Sao_Paulo',
        ];

        $this->actingAs($owner)->put($this->tenantUrl($tenant, '/painel/configuracoes'), $base + [
            'booking_window' => BookingWindow::Mensal->value,
            'release_day' => 31,
            'release_time' => '09:00',
        ])->assertSessionHasErrors('release_day');

        $this->actingAs($owner)->put($this->tenantUrl($tenant, '/painel/configuracoes'), $base + [
            'booking_window' => BookingWindow::Mensal->value,
            'release_day' => 15,
            'release_time' => '18:30',
            'release_confirmation' => true,
        ])->assertSessionHasNoErrors();

        $tenant->refresh();
        $this->assertSame(BookingWindow::Mensal, $tenant->booking_window);
        $this->assertSame(15, $tenant->release_day);
        $this->assertSame('18:30', substr($tenant->release_time, 0, 5));
        $this->assertTrue($tenant->release_confirmation);

        $this->actingAs($owner)->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('settings.booking_window', BookingWindow::Mensal->value)
                ->has('bookingRelease.notice'));
    }
}
