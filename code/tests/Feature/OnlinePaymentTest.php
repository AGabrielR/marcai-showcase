<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\BookingChannel;
use App\Enums\OnlinePaymentMode;
use App\Enums\OnlinePaymentStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\ClubCharge;
use App\Models\ClubPlan;
use App\Models\Customer;
use App\Models\OnlinePayment;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\ClubService;
use App\Services\OnlinePaymentService;
use App\Support\TenantContext;
use App\Support\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TenantTestCase;

class OnlinePaymentTest extends TenantTestCase
{
    use RefreshDatabase;

    protected string $mpStatus = 'pending';

    protected int $cancelled = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.online' => true]);
        $this->fakeMercadoPago();
    }

    protected function fakeMercadoPago(): void
    {
        Http::fake(function (ClientRequest $request) {
            $url = $request->url();

            if (str_contains($url, '/v1/payment_methods')) {
                return in_array($request->header('Authorization')[0], ['Bearer APP_USR-valido-1234567890', 'Bearer APP_USR-semperfil-1234567890'], true)
                    ? Http::response([['id' => 'pix']])
                    : Http::response(['message' => 'invalid'], 401);
            }

            if (str_contains($url, '/users/me')) {
                return $request->header('Authorization')[0] === 'Bearer APP_USR-valido-1234567890'
                    ? Http::response(['id' => 99, 'nickname' => 'BARBEARIA NAVALHA'])
                    : Http::response(['message' => 'invalid'], 401);
            }

            if ($request->method() === 'POST' && str_ends_with($url, '/cancel')) {
                $this->cancelled++;

                return Http::response(['id' => 'ORD01TESTE', 'status' => 'canceled']);
            }

            if ($request->method() === 'POST' && str_contains($url, '/v1/orders')) {
                return Http::response([
                    'id' => 'ORD01TESTE',
                    'status' => 'action_required',
                    'status_detail' => 'waiting_transfer',
                    'transactions' => ['payments' => [[
                        'id' => 'PAY01TESTE',
                        'reference_id' => '123456',
                        'status' => 'action_required',
                        'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer', 'qr_code' => '00020126580014br.gov.bcb.pix0136teste5204000053039865802BR'],
                    ]]],
                ], 201);
            }

            if (str_contains($url, '/v1/orders/ORD01TESTE')) {
                return Http::response([
                    'id' => 'ORD01TESTE',
                    'status' => $this->mpStatus === 'approved' ? 'processed' : 'action_required',
                    'status_detail' => $this->mpStatus === 'approved' ? 'accredited' : 'waiting_transfer',
                    'total_amount' => '100.00',
                    'total_paid_amount' => $this->mpStatus === 'approved' ? '100.00' : '0.00',
                    'last_updated_date' => now()->toIso8601String(),
                    'transactions' => ['payments' => [['id' => 'PAY01TESTE', 'reference_id' => '000go5xcru', 'payment_method' => ['ticket_url' => 'https://www.mercadopago.com.br/payments/123456/ticket?caller_id=1&hash=abc']]]],
                ]);
            }

            if (str_contains($url, '/v1/payments/123456')) {
                return Http::response(['id' => 123456, 'fee_details' => [['type' => 'mercadopago_fee', 'amount' => 0.99]]]);
            }

            return Http::response([], 404);
        });
    }

    protected function shop(OnlinePaymentMode $mode = OnlinePaymentMode::Oferecer, array $attributes = []): array
    {
        $tenant = $this->makeTenant(array_merge(['slug' => 'navalha', 'phone' => '(11) 3333-1010'], $attributes));
        $tenant->forceFill([
            'payment_gateway' => PaymentGateway::MercadoPago,
            'payment_credentials' => ['access_token' => 'APP_USR-valido-1234567890'],
            'payment_account_label' => 'BARBEARIA NAVALHA',
            'online_payment_mode' => $mode,
            'online_payment_hold_minutes' => 15,
        ])->save();

        $service = $this->makeService($tenant, 1, ['name' => 'Corte', 'price' => 100]);

        return [$tenant->refresh(), $service];
    }

    protected function book(Tenant $tenant, Service $service, string $time = '10:00'): Appointment
    {
        app(TenantContext::class)->set(null);

        $this->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $service->id,
            'scheduled_date' => $this->nextWeekday(),
            'start_time' => $time,
            'customer_name' => 'Juliana Alves',
            'customer_phone' => '(11) 98765-4321',
        ])->assertRedirect()->assertSessionHasNoErrors();

        return Appointment::withoutGlobalScope('tenant')->latest('id')->firstOrFail();
    }

    public function test_the_owner_connects_the_account_and_the_token_never_leaves_the_server(): void
    {
        $tenant = $this->makeTenant(['slug' => 'navalha']);
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/conta'), ['access_token' => 'APP_USR-errado-1234567890'])
            ->assertSessionHasErrors('access_token');

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/conta'), ['access_token' => 'APP_USR-valido-1234567890'])
            ->assertSessionHasNoErrors();

        $tenant->refresh();
        $this->assertSame('BARBEARIA NAVALHA', $tenant->payment_account_label);
        $this->assertSame('APP_USR-valido-1234567890', $tenant->payment_credentials['access_token']);
        $this->assertStringNotContainsString('APP_USR', (string) \DB::table('tenants')->where('id', $tenant->id)->value('payment_credentials'));
        $this->assertArrayNotHasKey('payment_credentials', $tenant->toArray());

        $this->actingAs($owner)
            ->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('onlinePayment.connected', true)
                ->where('onlinePayment.account', 'BARBEARIA NAVALHA'))
            ->assertDontSee('APP_USR-valido');
    }

    public function test_with_the_switch_off_nothing_shows_up(): void
    {
        config(['payments.online' => false]);
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('onlinePayment', null));

        auth()->logout();
        $appointment = $this->book($tenant, $service);

        $this->assertNull($appointment->payment_due_at);
        $this->get($this->tenantUrl($tenant, "/agendamento/{$appointment->code}"))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment', null));
        Http::assertNothingSent();
    }

    public function test_offered_pix_is_paid_and_the_appointment_is_settled_with_the_fee(): void
    {
        [$tenant, $service] = $this->shop();
        $appointment = $this->book($tenant, $service);

        $this->assertNull($appointment->payment_due_at);

        $this->get($this->tenantUrl($tenant, "/agendamento/{$appointment->code}"))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment.state', 'open')
                ->where('payment.mode', 'offered')
                ->where('payment.amount', 100)
                ->where('payment.pix', null));

        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))
            ->assertOk()
            ->assertJsonPath('payment.pix.code', '00020126580014br.gov.bcb.pix0136teste5204000053039865802BR')
            ->assertJsonPath('payment.pix.amount', 100);

        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/orders')
            && $request['type'] === 'online'
            && $request['processing_mode'] === 'automatic'
            && $request['total_amount'] === '100.00'
            && $request['transactions']['payments'][0]['payment_method'] === ['id' => 'pix', 'type' => 'bank_transfer']
            && $request['transactions']['payments'][0]['expiration_time'] === 'PT30M'
            && preg_match('/^[A-Za-z0-9_-]+$/', $request['external_reference'])
            && $request['external_reference'] === "appointment-{$appointment->id}"
            && $request->hasHeader('X-Idempotency-Key'));

        $this->mpStatus = 'approved';
        $this->travel(20)->seconds();

        $this->getJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))
            ->assertOk()
            ->assertJsonPath('payment.state', 'paid')
            ->assertJsonPath('payment.remaining', 0);

        $appointment->refresh();
        $this->assertNotNull($appointment->paid_at);
        $this->assertSame(PaymentMethod::Pix, $appointment->payment_method);
        $this->assertSame(AppointmentStatus::Confirmado, $appointment->status);

        $payment = OnlinePayment::withoutGlobalScope('tenant')->firstOrFail();
        $this->assertSame(OnlinePaymentStatus::Pago, $payment->status);
        $this->assertSame('0.99', $payment->fee);
        $this->assertSame('99.01', $payment->net_amount);
    }

    public function test_starting_twice_reuses_the_same_pix(): void
    {
        [$tenant, $service] = $this->shop();
        $appointment = $this->book($tenant, $service);

        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();

        $this->assertSame(1, OnlinePayment::withoutGlobalScope('tenant')->count());
        $this->assertCount(1, Http::recorded(fn (ClientRequest $request) => $request->method() === 'POST'));
    }

    public function test_required_pix_holds_the_slot_and_releases_it_when_not_paid(): void
    {
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        $appointment = $this->book($tenant, $service);

        $this->assertNotNull($appointment->payment_due_at);
        $this->assertSame(AppointmentStatus::Pendente, $appointment->status);

        $this->get($this->tenantUrl($tenant, "/agendamento/{$appointment->code}"))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment.mode', 'required')
                ->where('payment.due_label', fn ($label) => (bool) preg_match('/^\d{2}:\d{2}$/', $label)));

        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();

        $this->travel(10)->minutes();
        $this->assertSame(0, app(OnlinePaymentService::class)->expireHolds());

        $this->travel(10)->minutes();
        $this->assertSame(1, app(OnlinePaymentService::class)->expireHolds());

        $appointment->refresh();
        $this->assertSame(AppointmentStatus::Cancelado, $appointment->status);
        $this->assertSame(OnlinePaymentStatus::Expirado, OnlinePayment::withoutGlobalScope('tenant')->first()->status);
        $this->assertSame(1, $this->cancelled);

        $this->get($this->tenantUrl($tenant, "/agendamento/{$appointment->code}"))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment.state', 'expired'));
    }

    public function test_a_payment_that_arrives_before_the_release_keeps_the_slot(): void
    {
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        $appointment = $this->book($tenant, $service);
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();

        $this->mpStatus = 'approved';
        $this->travel(20)->minutes();

        $this->assertSame(0, app(OnlinePaymentService::class)->expireHolds());

        $appointment->refresh();
        $this->assertSame(AppointmentStatus::Confirmado, $appointment->status);
        $this->assertNotNull($appointment->paid_at);
        $this->assertNull($appointment->payment_due_at);
    }

    public function test_a_deposit_is_charged_and_the_rest_stays_to_pay_on_site(): void
    {
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        $tenant->forceFill(['online_payment_deposit_percent' => 30])->save();
        $appointment = $this->book($tenant, $service);

        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))
            ->assertJsonPath('payment.pix.amount', 30)
            ->assertJsonPath('payment.deposit', true);

        $this->mpStatus = 'approved';
        $this->travel(20)->seconds();
        $this->getJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertJsonPath('payment.state', 'paid');

        $appointment->refresh();
        $this->assertNull($appointment->paid_at);
        $this->assertSame('30.00', $appointment->deposit_paid);
        $this->assertSame(70.0, $appointment->amountToCharge());
        $this->assertSame('29.01', OnlinePayment::withoutGlobalScope('tenant')->first()->net_amount);
        $this->assertSame(AppointmentStatus::Confirmado, $appointment->status);
    }

    public function test_a_visit_the_club_covers_asks_for_no_pix(): void
    {
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        app(TenantContext::class)->set($tenant);
        $customer = Customer::create(['tenant_id' => $tenant->id, 'phone' => '11987654321', 'name' => 'Juliana Alves']);
        $plan = app(ClubService::class)->create([
            'name' => 'Clube do Corte', 'price' => 150, 'uses_per_cycle' => 4, 'active' => true, 'service_ids' => [$service->id],
        ]);
        app(ClubService::class)->enroll($customer, $plan);

        $appointment = $this->book($tenant, $service);

        $this->assertNotNull($appointment->club_membership_id);
        $this->assertNull($appointment->payment_due_at);

        $this->get($this->tenantUrl($tenant, "/agendamento/{$appointment->code}"))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment', null));

        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertStatus(422);
    }

    public function test_the_notification_confirms_by_asking_the_gateway_and_checks_the_signature(): void
    {
        [$tenant, $service] = $this->shop();
        $appointment = $this->book($tenant, $service);
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();
        $tenant->forceFill(['payment_credentials' => ['access_token' => 'APP_USR-valido-1234567890', 'webhook_secret' => 'segredo']])->save();
        $this->mpStatus = 'approved';

        $this->postJson($this->tenantUrl($tenant, '/pagamentos/notificacao?data.id=ORD01TESTE&type=order'), ['type' => 'order', 'data' => ['id' => 'ORD01TESTE']], [
            'x-signature' => 'ts=1700000000,v1=assinaturafalsa',
            'x-request-id' => 'req-1',
        ])->assertOk();

        $this->assertNull($appointment->refresh()->paid_at);

        $signature = hash_hmac('sha256', 'id:ORD01TESTE;request-id:req-1;ts:1700000000;', 'segredo');

        $this->postJson($this->tenantUrl($tenant, '/pagamentos/notificacao?data.id=ORD01TESTE&type=order'), ['type' => 'order', 'data' => ['id' => 'ORD01TESTE']], [
            'x-signature' => "ts=1700000000,v1={$signature}",
            'x-request-id' => 'req-1',
        ])->assertOk();

        $this->assertNotNull($appointment->refresh()->paid_at);
    }

    public function test_a_notification_on_another_business_changes_nothing(): void
    {
        [$tenant, $service] = $this->shop();
        $appointment = $this->book($tenant, $service);
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();
        [$other] = $this->shop(OnlinePaymentMode::Oferecer, ['slug' => 'outra']);
        $this->mpStatus = 'approved';

        $this->postJson($this->tenantUrl($other, '/pagamentos/notificacao?data.id=ORD01TESTE&type=order'))->assertOk();

        $this->assertNull($appointment->refresh()->paid_at);
        $this->get($this->tenantUrl($other, "/agendamento/{$appointment->code}/pagamento"))->assertNotFound();
    }

    public function test_bookings_made_in_the_panel_never_ask_for_pix(): void
    {
        [$tenant, $service] = $this->shop(OnlinePaymentMode::Exigir);
        $appointment = Appointment::factory()->create([
            'tenant_id' => $tenant->id,
            'service_id' => $service->id,
            'price' => 100,
            'status' => AppointmentStatus::Confirmado,
            'channel' => BookingChannel::Painel,
            'professional_id' => null,
            'location_id' => null,
        ]);

        $this->assertFalse(app(OnlinePaymentService::class)->appliesTo($appointment->load('tenant')));
    }

    public function test_requiring_pix_needs_a_connected_account(): void
    {
        $tenant = $this->makeTenant(['slug' => 'navalha']);
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->put($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online'), ['mode' => OnlinePaymentMode::Exigir->value, 'hold_minutes' => 15])
            ->assertSessionHasErrors('mode');
    }

    public function test_the_club_fee_gets_a_pay_link_and_is_settled_by_pix(): void
    {
        [$tenant, $service] = $this->shop();
        app(TenantContext::class)->set($tenant);
        $customer = Customer::create(['tenant_id' => $tenant->id, 'phone' => '11987654321', 'name' => 'Juliana Alves']);
        $plan = app(ClubService::class)->create([
            'name' => 'Clube do Corte', 'price' => 100, 'uses_per_cycle' => 4, 'active' => true, 'service_ids' => [$service->id],
        ]);
        app(ClubService::class)->enroll($customer, $plan);
        $charge = ClubCharge::withoutGlobalScope('tenant')->firstOrFail();

        $message = WhatsAppMessage::clubChargeMessage($charge);
        $this->assertStringContainsString('/clube/mensalidade/', $message);
        $token = $charge->refresh()->pay_token;
        app(TenantContext::class)->set(null);

        $this->get($this->tenantUrl($tenant, "/clube/mensalidade/{$token}"))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PublicSite/ClubCharge')
                ->where('charge.first_name', 'Juliana')
                ->where('payment.state', 'open'));

        $this->postJson($this->tenantUrl($tenant, "/clube/mensalidade/{$token}/pix"))
            ->assertJsonPath('payment.pix.amount', 100);

        $this->mpStatus = 'approved';
        $this->travel(20)->seconds();

        $this->getJson($this->tenantUrl($tenant, "/clube/mensalidade/{$token}/situacao"))->assertJsonPath('payment.state', 'paid');

        $charge->refresh();
        $this->assertNotNull($charge->paid_at);
        $this->assertSame(PaymentMethod::Pix, $charge->payment_method);

        $this->get($this->tenantUrl($tenant, '/clube/mensalidade/'.str_repeat('a', 32)))->assertNotFound();
    }

    public function test_the_owner_is_told_when_a_pix_arrives(): void
    {
        \Illuminate\Support\Facades\Event::fake([\App\Events\PixReceived::class]);
        [$tenant, $service] = $this->shop();
        $appointment = $this->book($tenant, $service);
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();

        $this->mpStatus = 'approved';
        $this->travel(20)->seconds();
        $this->getJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertJsonPath('payment.state', 'paid');
        $this->travel(20)->seconds();
        $this->getJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertJsonPath('payment.state', 'paid');

        \Illuminate\Support\Facades\Event::assertDispatchedTimes(\App\Events\PixReceived::class, 1);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\PixReceived::class, fn ($event) => $event->tenant->is($tenant)
            && $event->title === 'Pix recebido'
            && str_contains($event->body, 'Juliana Alves pagou R$ 100,00 (você recebe R$ 99,01)')
            && $event->broadcastAs() === 'pix.received');
    }

    public function test_every_business_sees_online_payment_while_it_is_on(): void
    {
        [$tenant] = $this->shop();
        [$other] = $this->shop(OnlinePaymentMode::Oferecer, ['slug' => 'outra']);

        $this->assertTrue(app(OnlinePaymentService::class)->availableFor($tenant));
        $this->assertTrue(app(OnlinePaymentService::class)->availableFor($other));

        config(['payments.online' => false]);
        $this->assertFalse(app(OnlinePaymentService::class)->availableFor($other));
    }

    public function test_cancelling_in_the_panel_cancels_the_open_pix(): void
    {
        [$tenant, $service] = $this->shop();
        $owner = $this->makeOwner($tenant);
        $appointment = $this->book($tenant, $service);
        $this->postJson($this->tenantUrl($tenant, "/agendamento/{$appointment->code}/pagamento"))->assertOk();

        $this->actingAs($owner)
            ->patch($this->tenantUrl($tenant, "/painel/agendamentos/{$appointment->id}"), ['status' => AppointmentStatus::Cancelado->value])
            ->assertRedirect();

        $this->assertSame(AppointmentStatus::Cancelado, $appointment->refresh()->status);
        $this->assertSame(1, $this->cancelled);
        $this->assertSame(OnlinePaymentStatus::Cancelado, OnlinePayment::withoutGlobalScope('tenant')->first()->status);
    }

    public function test_a_valid_token_that_cannot_read_the_profile_still_connects(): void
    {
        $tenant = $this->makeTenant(['slug' => 'navalha']);
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/conta'), ['access_token' => 'APP_USR-semperfil-1234567890'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Conta Mercado Pago', $tenant->refresh()->payment_account_label);

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/conta'), ['access_token' => 'TEST-1234567890-abcdef'])
            ->assertSessionHasErrors(['access_token' => 'Esse é o Access Token de teste. Use o de produção, que começa com APP_USR-.']);

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/conta'), ['access_token' => 'APP_USR-1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f'])
            ->assertSessionHasErrors(['access_token' => 'Essa é a Public Key. Copie o Access Token, que fica logo abaixo dela nas credenciais de produção e é bem mais longo.']);

        Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->header('Authorization')[0] ?? '', '1a2b3c4d-1a2b'));
    }

    public function test_the_owner_can_test_the_connection_without_charging_anyone(): void
    {
        [$tenant] = $this->shop();
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->post($this->tenantUrl($tenant, '/painel/configuracoes/pagamento-online/teste'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'cancelado em seguida'));

        $this->assertSame(1, $this->cancelled);
        $this->assertNotNull($tenant->refresh()->payment_tested_at);
        $this->assertSame(0, OnlinePayment::withoutGlobalScope('tenant')->count());
        Http::assertSent(fn (ClientRequest $request) => str_ends_with($request->url(), '/v1/orders')
            && $request['total_amount'] === '1.00'
            && preg_match('/^teste-\d+-\d{14}$/', $request['external_reference']));

        $this->actingAs($owner)
            ->get($this->tenantUrl($tenant, '/painel/configuracoes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('onlinePayment.tested_at', fn ($value) => $value !== null));
    }
}
