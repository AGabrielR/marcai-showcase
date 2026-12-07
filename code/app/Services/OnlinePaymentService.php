<?php

namespace App\Services;

use App\Contracts\PixGateway;
use App\Enums\AppointmentStatus;
use App\Enums\BookingChannel;
use App\Enums\OnlinePaymentMode;
use App\Enums\OnlinePaymentStatus;
use App\Enums\QuoteStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentMethod;
use App\Events\PixReceived;
use App\Exceptions\PaymentGatewayException;
use App\Models\Appointment;
use App\Models\ClubCharge;
use App\Models\OnlinePayment;
use App\Models\QuoteRequest;
use App\Models\Tenant;
use App\Services\Gateways\MercadoPagoGateway;
use App\Support\BrazilianDate;
use App\Support\QrCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OnlinePaymentService
{
    public const HOLD_MINUTES = [10, 15, 30, 60];

    public const OFFER_MINUTES = 30;

    public const CLUB_MINUTES = 60;

    public const GRACE_MINUTES = 2;

    public const SYNC_EVERY_SECONDS = 15;

    public const MIN_AMOUNT = 1.0;

    public function __construct(
        protected AvailabilityService $availability,
        protected ClubService $clubs,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('payments.online');
    }

    public function availableFor(?Tenant $tenant): bool
    {
        return $tenant !== null && $this->enabled();
    }

    public function connected(Tenant $tenant): bool
    {
        return $this->availableFor($tenant)
            && $tenant->payment_gateway !== null
            && ! empty(($tenant->payment_credentials ?? [])['access_token']);
    }

    public function mode(Tenant $tenant): OnlinePaymentMode
    {
        if (! $this->connected($tenant)) {
            return OnlinePaymentMode::Desligado;
        }

        return $tenant->online_payment_mode ?? OnlinePaymentMode::Desligado;
    }

    public function gateway(Tenant $tenant): PixGateway
    {
        return match ($tenant->payment_gateway) {
            default => app(MercadoPagoGateway::class),
        };
    }

    public function connect(Tenant $tenant, string $accessToken, ?string $webhookSecret): Tenant
    {
        $credentials = array_filter([
            'access_token' => trim($accessToken),
            'webhook_secret' => $webhookSecret ? trim($webhookSecret) : null,
        ]);

        try {
            $label = app(MercadoPagoGateway::class)->account($credentials);
        } catch (PaymentGatewayException $exception) {
            $this->log('warning', 'account.connect_refused', ['tenant' => $tenant->id, 'reason' => $exception->getMessage()]);

            throw ValidationException::withMessages(['access_token' => $exception->getMessage()]);
        }

        $this->log('info', 'account.connected', ['tenant' => $tenant->id, 'account' => $label, 'webhook_secret' => isset($credentials['webhook_secret'])]);

        $tenant->forceFill([
            'payment_gateway' => PaymentGateway::MercadoPago,
            'payment_credentials' => $credentials,
            'payment_account_label' => Str::limit($label, 150, ''),
            'payment_tested_at' => null,
        ])->save();

        return $tenant->refresh();
    }

    public function testConnection(Tenant $tenant): string
    {
        if (! $this->connected($tenant)) {
            throw ValidationException::withMessages(['test' => 'Conecte a conta antes de testar.']);
        }

        $gateway = $this->gateway($tenant);
        $credentials = $tenant->payment_credentials ?? [];

        try {
            $created = $gateway->create($credentials, [
                'amount' => 1,
                'description' => "Teste de conexão · {$tenant->name}",
                'reference' => 'teste-'.$tenant->id.'-'.now()->format('YmdHis'),
                'payer_email' => config('payments.payer_email'),
                'expires_at' => CarbonImmutable::now()->addMinutes(30),
            ]);
            $gateway->cancel($credentials, $created['id']);
        } catch (PaymentGatewayException $exception) {
            $this->log('warning', 'account.test_failed', ['tenant' => $tenant->id, 'reason' => $exception->getMessage()]);

            throw ValidationException::withMessages(['test' => $exception->getMessage()]);
        }

        $tenant->forceFill(['payment_tested_at' => now()])->save();
        $this->log('info', 'account.test_ok', ['tenant' => $tenant->id, 'external_id' => $created['id']]);

        return "Tudo certo: um Pix de teste de R$ 1,00 foi gerado na conta {$tenant->payment_account_label} e cancelado em seguida. Ninguém pagou nada.";
    }

    public function disconnect(Tenant $tenant): Tenant
    {
        $tenant->forceFill([
            'payment_gateway' => null,
            'payment_credentials' => null,
            'payment_account_label' => null,
            'payment_tested_at' => null,
            'online_payment_mode' => OnlinePaymentMode::Desligado,
        ])->save();

        $this->log('info', 'account.disconnected', ['tenant' => $tenant->id]);

        return $tenant->refresh();
    }

    public function updateRules(Tenant $tenant, array $data): Tenant
    {
        $mode = OnlinePaymentMode::from((int) $data['mode']);

        $tenant->forceFill([
            'online_payment_mode' => $mode,
            'online_payment_deposit_percent' => $mode === OnlinePaymentMode::Exigir && ! empty($data['deposit_percent']) && (int) $data['deposit_percent'] < 100
                ? (int) $data['deposit_percent']
                : null,
            'online_payment_hold_minutes' => (int) ($data['hold_minutes'] ?? $tenant->online_payment_hold_minutes ?? 15),
        ])->save();

        $this->log('info', 'rules.updated', [
            'tenant' => $tenant->id,
            'mode' => $mode->label(),
            'deposit_percent' => $tenant->online_payment_deposit_percent,
            'hold_minutes' => $tenant->online_payment_hold_minutes,
        ]);

        return $tenant->refresh();
    }

    public function amountFor(Appointment $appointment): float
    {
        $tenant = $appointment->tenant;
        $toCharge = $appointment->amountToCharge();

        if ($toCharge <= 0) {
            return 0.0;
        }

        $percent = $tenant->online_payment_deposit_percent;

        if ($this->mode($tenant) === OnlinePaymentMode::Exigir && $percent && $percent < 100 && (float) ($appointment->deposit_paid ?? 0) <= 0) {
            return round(max(self::MIN_AMOUNT, $toCharge * $percent / 100), 2);
        }

        return round($toCharge, 2);
    }

    public function appliesTo(Appointment $appointment): bool
    {
        $tenant = $appointment->tenant;

        return $this->mode($tenant) !== OnlinePaymentMode::Desligado
            && $appointment->channel === BookingChannel::Site
            && $appointment->quote_request_id === null
            && $appointment->status !== AppointmentStatus::Cancelado
            && $appointment->paid_at === null
            && $this->amountFor($appointment) >= self::MIN_AMOUNT;
    }

    public function requiresUpfront(Appointment $appointment): bool
    {
        return $this->appliesTo($appointment)
            && $this->mode($appointment->tenant) === OnlinePaymentMode::Exigir
            && (float) ($appointment->deposit_paid ?? 0) <= 0;
    }

    public function holdIfRequired(Appointment $appointment): Appointment
    {
        $appointment->loadMissing('tenant');

        if (! $this->requiresUpfront($appointment)) {
            return $appointment;
        }

        $tenant = $appointment->tenant;
        $due = now()->addMinutes($tenant->online_payment_hold_minutes ?: 15);
        $start = CarbonImmutable::parse($appointment->scheduled_date->toDateString().' '.$appointment->start_time, $tenant->timezone);

        if ($start->isAfter(now()) && $start->isBefore($due)) {
            $due = $start;
        }

        $appointment->update(['payment_due_at' => $due->copy()->setTimezone(config('app.timezone'))]);

        return $appointment;
    }

    public function startForAppointment(Appointment $appointment): OnlinePayment
    {
        $appointment->loadMissing(['tenant', 'service', 'items']);
        $tenant = $appointment->tenant;

        if (! $this->appliesTo($appointment)) {
            throw ValidationException::withMessages(['payment' => 'Este agendamento não tem nada para pagar pelo Pix.']);
        }

        if ($appointment->payment_due_at && $appointment->payment_due_at->isPast()) {
            throw ValidationException::withMessages(['payment' => 'O tempo para pagar acabou.']);
        }

        $open = $this->openFor($appointment->payments());

        if ($open) {
            return $open;
        }

        $appointment->refresh();

        if (! $this->appliesTo($appointment)) {
            throw ValidationException::withMessages(['payment' => 'Este agendamento já está pago.']);
        }

        $expires = $appointment->payment_due_at
            ? CarbonImmutable::parse($appointment->payment_due_at)
            : CarbonImmutable::now()->addMinutes(self::OFFER_MINUTES);

        $what = $tenant->sellsProducts() ? 'Pedido' : ($appointment->service?->name ?? 'Agendamento');

        return $this->create($tenant, [
            'appointment_id' => $appointment->id,
            'amount' => $this->amountFor($appointment),
            'description' => "{$what} · {$tenant->name} · {$appointment->code}",
            'reference' => "appointment-{$appointment->id}",
            'payer_email' => $appointment->customer_email,
            'expires_at' => $expires,
        ]);
    }

    public function startForQuote(QuoteRequest $quote): OnlinePayment
    {
        $quote->loadMissing(['tenant', 'service']);
        $tenant = $quote->tenant;

        if ($quote->status !== QuoteStatus::AguardandoSinal || ! $quote->hasDeposit() || app(QuoteService::class)->depositRoute($quote)['mode'] !== 'automatic') {
            throw ValidationException::withMessages(['payment' => 'Este orçamento não está esperando o sinal pelo Pix.']);
        }

        if (! $quote->deposit_due_at || $quote->deposit_due_at->isPast()) {
            throw ValidationException::withMessages(['payment' => 'O prazo para pagar o sinal acabou.']);
        }

        $open = $this->openFor(OnlinePayment::query()->withoutGlobalScope('tenant')->where('quote_request_id', $quote->id));

        if ($open) {
            return $open;
        }

        $appointment = Appointment::query()
            ->withoutGlobalScope('tenant')
            ->where('quote_request_id', $quote->id)
            ->blocking()
            ->orderBy('scheduled_date')
            ->orderBy('start_time')
            ->first();

        if (! $appointment || $quote->refresh()->status !== QuoteStatus::AguardandoSinal) {
            throw ValidationException::withMessages(['payment' => 'Este orçamento não está esperando o sinal pelo Pix.']);
        }

        return $this->create($tenant, [
            'appointment_id' => $appointment->id,
            'quote_request_id' => $quote->id,
            'amount' => round(min((float) $quote->deposit, (float) $appointment->price), 2),
            'description' => 'Sinal · '.($quote->service?->name ?? 'Orçamento')." · {$tenant->name}",
            'reference' => "quote-{$quote->id}",
            'payer_email' => $quote->customer_email ?? null,
            'expires_at' => CarbonImmutable::parse($quote->deposit_due_at),
        ]);
    }

    public function quoteState(QuoteRequest $quote): array
    {
        $paid = OnlinePayment::query()->withoutGlobalScope('tenant')->where('quote_request_id', $quote->id)->where('status', OnlinePaymentStatus::Pago)->exists();
        $open = $paid ? null : $this->openFor(OnlinePayment::query()->withoutGlobalScope('tenant')->where('quote_request_id', $quote->id));

        return [
            'state' => $paid || $quote->deposit_paid_at ? 'paid' : 'open',
            'mode' => 'required',
            'amount' => (float) $quote->deposit,
            'total' => (float) $quote->deposit,
            'remaining' => 0,
            'deposit' => false,
            'club_amount' => 0,
            'pix' => $open ? $this->pixPayload($open) : null,
        ];
    }

    public function forQuote(QuoteRequest $quote): ?array
    {
        $payment = OnlinePayment::query()
            ->withoutGlobalScope('tenant')
            ->where('quote_request_id', $quote->id)
            ->whereIn('status', [OnlinePaymentStatus::Pago, OnlinePaymentStatus::Pendente])
            ->latest()
            ->first();

        if (! $payment) {
            return null;
        }

        return [
            'status_label' => $payment->status->label(),
            'paid' => $payment->status === OnlinePaymentStatus::Pago,
            'amount' => (float) $payment->amount,
            'fee' => $payment->fee !== null ? (float) $payment->fee : null,
            'net' => $payment->net_amount !== null ? (float) $payment->net_amount : null,
            'paid_at' => BrazilianDate::dateTime($payment->paid_at),
        ];
    }

    public function clubChargeLink(ClubCharge $charge): ?string
    {
        $tenant = Tenant::query()->find($charge->tenant_id);

        if (! $tenant || ! $this->connected($tenant) || $charge->paid_at) {
            return null;
        }

        if (! $charge->pay_token) {
            $charge->forceFill(['pay_token' => Str::random(32)])->save();
        }

        return $tenant->url.'/clube/mensalidade/'.$charge->pay_token;
    }

    public function findClubCharge(Tenant $tenant, string $token): ?ClubCharge
    {
        return ClubCharge::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('pay_token', $token)
            ->first();
    }

    public function startForClubCharge(ClubCharge $charge): OnlinePayment
    {
        $tenant = Tenant::query()->findOrFail($charge->tenant_id);

        if (! $this->connected($tenant) || $charge->paid_at) {
            throw ValidationException::withMessages(['payment' => 'Esta mensalidade não está aberta para pagamento pelo Pix.']);
        }

        $open = $this->openFor(OnlinePayment::query()->withoutGlobalScope('tenant')->where('club_charge_id', $charge->id));

        if ($open) {
            return $open;
        }

        if ($charge->refresh()->paid_at) {
            throw ValidationException::withMessages(['payment' => 'Esta mensalidade já está paga.']);
        }

        $membership = $charge->membership;

        return $this->create($tenant, [
            'club_charge_id' => $charge->id,
            'amount' => (float) $charge->amount,
            'description' => 'Mensalidade '.($membership?->plan?->name ?? 'da assinatura')." · {$tenant->name}",
            'reference' => "club-charge-{$charge->id}",
            'payer_email' => null,
            'expires_at' => CarbonImmutable::now()->addMinutes(self::CLUB_MINUTES),
        ]);
    }

    public function notified(Tenant $tenant, string $externalId, ?string $signature, ?string $requestId): void
    {
        $context = ['tenant' => $tenant->id, 'external_id' => $externalId, 'request_id' => $requestId, 'signed' => $signature !== null];

        if (! $this->connected($tenant)) {
            $this->log('info', 'notification.ignored', $context + ['reason' => 'negócio sem conta conectada']);

            return;
        }

        if (! $this->gateway($tenant)->validNotification($tenant->payment_credentials ?? [], $externalId, $signature, $requestId)) {
            $this->log('warning', 'notification.bad_signature', $context);

            return;
        }

        $payment = OnlinePayment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('external_id', $externalId)
            ->first();

        $this->log('info', 'notification.received', $context + ['payment' => $payment?->id, 'matched' => $payment !== null]);

        if ($payment) {
            $this->sync($payment, force: true);
        }
    }

    public function sync(OnlinePayment $payment, bool $force = false): OnlinePayment
    {
        if (! $payment->isPending() || ! $payment->external_id) {
            return $payment;
        }

        if (! $force && $payment->synced_at && $payment->synced_at->diffInSeconds(now()) < self::SYNC_EVERY_SECONDS) {
            return $payment;
        }

        $tenant = Tenant::query()->find($payment->tenant_id);

        if (! $tenant || ! $this->connected($tenant)) {
            return $payment;
        }

        $payment->forceFill(['synced_at' => now()])->save();

        try {
            $result = $this->gateway($tenant)->fetch($tenant->payment_credentials ?? [], $payment->external_id);
        } catch (PaymentGatewayException $exception) {
            $this->log('warning', 'payment.sync_failed', ['payment' => $payment->id, 'tenant' => $payment->tenant_id, 'reason' => $exception->getMessage()]);

            return $payment;
        }

        if ($result['status'] !== 'pending') {
            $this->log('info', 'payment.status_changed', ['payment' => $payment->id, 'tenant' => $payment->tenant_id, 'external_id' => $payment->external_id, 'status' => $result['status']]);
        }

        return match ($result['status']) {
            'paid' => $this->markPaid($payment, $result),
            'cancelled' => tap($payment)->update(['status' => OnlinePaymentStatus::Cancelado]),
            default => $payment,
        };
    }

    public function markPaid(OnlinePayment $payment, array $result): OnlinePayment
    {
        $announce = false;

        $paid = DB::transaction(function () use ($payment, $result, &$announce) {
            $payment = OnlinePayment::query()->withoutGlobalScope('tenant')->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === OnlinePaymentStatus::Pago) {
                return $payment;
            }

            $amount = (float) $payment->amount;
            $fee = isset($result['fee']) ? (float) $result['fee'] : null;

            $payment->update([
                'status' => OnlinePaymentStatus::Pago,
                'paid_at' => $result['paid_at'] ?? now(),
                'fee' => $fee,
                'net_amount' => $fee !== null ? round($amount - $fee, 2) : null,
            ]);

            if ($payment->quote_request_id) {
                $this->applyToQuote($payment);
            } elseif ($payment->appointment_id) {
                $this->applyToAppointment($payment);
            }

            if ($payment->club_charge_id) {
                $charge = ClubCharge::query()->withoutGlobalScope('tenant')->find($payment->club_charge_id);

                if ($charge && ! $charge->paid_at) {
                    $this->clubs->confirmCharge($charge, PaymentMethod::Pix);
                }
            }

            $announce = true;

            $this->log('info', 'payment.paid', [
                'payment' => $payment->id,
                'tenant' => $payment->tenant_id,
                'external_id' => $payment->external_id,
                'appointment' => $payment->appointment_id,
                'club_charge' => $payment->club_charge_id,
                'amount' => $amount,
                'fee' => $fee,
                'net' => $fee !== null ? round($amount - $fee, 2) : null,
            ]);

            return $payment->refresh();
        });

        if ($announce) {
            $this->announce($paid);
        }

        return $paid;
    }

    public function announce(OnlinePayment $payment): void
    {
        try {
            $tenant = Tenant::query()->find($payment->tenant_id);

            if (! $tenant) {
                return;
            }

            $value = 'R$ '.number_format((float) $payment->amount, 2, ',', '.');
            $net = $payment->net_amount !== null ? ' (você recebe R$ '.number_format((float) $payment->net_amount, 2, ',', '.').')' : '';

            if ($payment->quote_request_id) {
                $quote = QuoteRequest::query()->withoutGlobalScope('tenant')->find($payment->quote_request_id);

                PixReceived::dispatch($tenant, $payment->id, 'Pix recebido: sinal', ($quote?->customer_name ?? 'Cliente')." pagou o sinal do orçamento: {$value}{$net}. O horário está garantido.", '/painel/orcamentos?pedido='.$payment->quote_request_id);

                return;
            }

            if ($payment->club_charge_id) {
                $charge = ClubCharge::query()->withoutGlobalScope('tenant')->with('membership.customer', 'membership.plan')->find($payment->club_charge_id);
                $who = $charge?->membership?->customer?->name ?? 'Cliente';
                $plan = $charge?->membership?->plan?->name ?? 'plano';

                PixReceived::dispatch($tenant, $payment->id, 'Pix recebido: mensalidade', "{$who} pagou a mensalidade do {$plan}: {$value}{$net}.", '/painel/clube?aba=mensalidades');

                return;
            }

            $appointment = Appointment::query()->withoutGlobalScope('tenant')->with('service')->find($payment->appointment_id);

            if (! $appointment) {
                return;
            }

            $what = $tenant->sellsProducts() ? 'pedido' : ($appointment->service?->name ?? 'agendamento');
            $when = $appointment->scheduled_date->format('d/m').' às '.substr((string) $appointment->start_time, 0, 5);

            if ($appointment->status === AppointmentStatus::Cancelado) {
                PixReceived::dispatch($tenant, $payment->id, 'Pix recebido de um agendamento cancelado', "{$appointment->customer_name} pagou {$value} depois do cancelamento ({$when}). Devolva pelo app do {$payment->gateway->label()}.", '/painel/agendamentos');

                return;
            }

            $kind = $appointment->paid_at ? '' : ' de sinal';

            PixReceived::dispatch($tenant, $payment->id, 'Pix recebido', "{$appointment->customer_name} pagou {$value}{$kind}{$net} · {$what}, {$when}.", '/painel/agendamentos');
        } catch (\Throwable $exception) {
            $this->log('warning', 'payment.announce_failed', ['payment' => $payment->id, 'reason' => $exception->getMessage()]);
        }
    }

    public function expireHolds(): int
    {
        $expired = 0;

        Appointment::query()
            ->withoutGlobalScope('tenant')
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->whereNull('paid_at')
            ->where('status', AppointmentStatus::Pendente)
            ->with('tenant')
            ->limit(200)
            ->get()
            ->each(function (Appointment $appointment) use (&$expired) {
                foreach ($appointment->payments()->where('status', OnlinePaymentStatus::Pendente)->get() as $payment) {
                    $this->sync($payment, force: true);
                }

                $appointment->refresh();

                if ($appointment->paid_at || (float) ($appointment->deposit_paid ?? 0) > 0 || $appointment->status !== AppointmentStatus::Pendente) {
                    return;
                }

                $appointment->update(['status' => AppointmentStatus::Cancelado, 'payment_due_at' => null]);
                $this->cancelOpen($appointment, OnlinePaymentStatus::Expirado);
                $this->availability->forgetDate($appointment->tenant, $appointment->scheduled_date->toDateString());
                $this->log('info', 'hold.released', ['tenant' => $appointment->tenant_id, 'appointment' => $appointment->id, 'code' => $appointment->code]);
                $expired++;
            });

        return $expired;
    }

    public function cancelOpen(Appointment $appointment, OnlinePaymentStatus $as = OnlinePaymentStatus::Cancelado): void
    {
        $tenant = Tenant::query()->find($appointment->tenant_id);

        foreach ($appointment->payments()->where('status', OnlinePaymentStatus::Pendente)->get() as $payment) {
            if ($tenant && $this->connected($tenant) && $payment->external_id) {
                try {
                    $this->gateway($tenant)->cancel($tenant->payment_credentials ?? [], $payment->external_id);
                } catch (PaymentGatewayException $exception) {
                    $this->log('warning', 'payment.cancel_failed', ['payment' => $payment->id, 'tenant' => $payment->tenant_id, 'reason' => $exception->getMessage()]);
                }
            }

            $payment->update(['status' => $as]);
            $this->log('info', 'payment.cancelled', ['payment' => $payment->id, 'tenant' => $payment->tenant_id, 'appointment' => $appointment->id, 'as' => $as->label()]);
        }
    }

    public function syncPending(): int
    {
        $checked = 0;

        OnlinePayment::query()
            ->withoutGlobalScope('tenant')
            ->where('status', OnlinePaymentStatus::Pendente)
            ->where('created_at', '<', now()->subMinute())
            ->where(fn ($query) => $query->whereNull('synced_at')->orWhere('synced_at', '<', now()->subMinutes(2)))
            ->where('expires_at', '>', now()->subMinutes(self::GRACE_MINUTES + 5))
            ->orderBy('synced_at')
            ->limit(50)
            ->get()
            ->each(function (OnlinePayment $payment) use (&$checked) {
                $this->sync($payment, force: true);
                $checked++;
            });

        OnlinePayment::query()
            ->withoutGlobalScope('tenant')
            ->where('status', OnlinePaymentStatus::Pendente)
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES + 5))
            ->update(['status' => OnlinePaymentStatus::Expirado]);

        return $checked;
    }

    public function refresh(Appointment|ClubCharge|QuoteRequest $owner): void
    {
        $query = match (true) {
            $owner instanceof Appointment => $owner->payments(),
            $owner instanceof QuoteRequest => OnlinePayment::query()->withoutGlobalScope('tenant')->where('quote_request_id', $owner->id),
            default => OnlinePayment::query()->withoutGlobalScope('tenant')->where('club_charge_id', $owner->id),
        };

        foreach ($query->where('status', OnlinePaymentStatus::Pendente)->get() as $payment) {
            $this->sync($payment);
        }

        $owner->refresh();
    }

    public function publicState(Appointment $appointment): ?array
    {
        $appointment->loadMissing('tenant');
        $tenant = $appointment->tenant;

        if (! $this->availableFor($tenant) || $appointment->channel !== BookingChannel::Site || $appointment->quote_request_id !== null) {
            return null;
        }

        $paid = $appointment->payments()->where('status', OnlinePaymentStatus::Pago)->latest('paid_at')->first();

        if ($paid) {
            return [
                'state' => 'paid',
                'amount' => (float) $paid->amount,
                'full' => $appointment->paid_at !== null,
                'remaining' => $appointment->paid_at ? 0 : $appointment->amountToCharge(),
            ];
        }

        if ($appointment->status === AppointmentStatus::Cancelado) {
            return $appointment->payments()->where('status', OnlinePaymentStatus::Expirado)->exists()
                ? ['state' => 'expired']
                : null;
        }

        if (! $this->appliesTo($appointment)) {
            return null;
        }

        $open = $this->openFor($appointment->payments());

        return [
            'state' => 'open',
            'mode' => $this->mode($tenant) === OnlinePaymentMode::Exigir ? 'required' : 'offered',
            'amount' => $this->amountFor($appointment),
            'total' => $appointment->amountToCharge(),
            'club_amount' => (float) ($appointment->club_amount ?? 0),
            'deposit' => $this->amountFor($appointment) < $appointment->amountToCharge(),
            'due_at' => $appointment->payment_due_at?->toIso8601String(),
            'due_label' => $appointment->payment_due_at ? $appointment->payment_due_at->setTimezone($tenant->timezone)->format('H:i') : null,
            'pix' => $open ? $this->pixPayload($open) : null,
            'gateway' => $tenant->payment_gateway?->label(),
        ];
    }

    public function clubChargeState(ClubCharge $charge): array
    {
        $open = $this->openFor(OnlinePayment::query()->withoutGlobalScope('tenant')->where('club_charge_id', $charge->id));

        return [
            'state' => $charge->paid_at ? 'paid' : 'open',
            'mode' => 'required',
            'amount' => (float) $charge->amount,
            'total' => (float) $charge->amount,
            'remaining' => 0,
            'deposit' => false,
            'club_amount' => 0,
            'pix' => ! $charge->paid_at && $open ? $this->pixPayload($open) : null,
        ];
    }

    public function forPanel(Appointment $appointment): ?array
    {
        $payment = $appointment->payments()
            ->whereIn('status', [OnlinePaymentStatus::Pago, OnlinePaymentStatus::Pendente])
            ->latest()
            ->first();

        if (! $payment) {
            return null;
        }

        return [
            'status' => $payment->status->value,
            'status_label' => $payment->status->label(),
            'amount' => (float) $payment->amount,
            'fee' => $payment->fee !== null ? (float) $payment->fee : null,
            'net' => $payment->net_amount !== null ? (float) $payment->net_amount : null,
            'paid_at' => BrazilianDate::dateTime($payment->paid_at),
            'gateway' => $payment->gateway->label(),
            'after_cancel' => $payment->status === OnlinePaymentStatus::Pago && $appointment->status === AppointmentStatus::Cancelado,
        ];
    }

    public function settings(Tenant $tenant): ?array
    {
        if (! $this->availableFor($tenant)) {
            return null;
        }

        return [
            'connected' => $this->connected($tenant),
            'gateway' => $tenant->payment_gateway?->label() ?? PaymentGateway::MercadoPago->label(),
            'account' => $tenant->payment_account_label,
            'tested_at' => BrazilianDate::dateTime($tenant->payment_tested_at),
            'has_webhook_secret' => ! empty(($tenant->payment_credentials ?? [])['webhook_secret']),
            'mode' => ($tenant->online_payment_mode ?? OnlinePaymentMode::Desligado)->value,
            'deposit_percent' => $tenant->online_payment_deposit_percent,
            'hold_minutes' => $tenant->online_payment_hold_minutes ?: 15,
            'hold_options' => self::HOLD_MINUTES,
            'notification_url' => $tenant->url.'/pagamentos/notificacao',
            'notification_secure' => str_starts_with($tenant->url, 'https://'),
            'recent' => $this->recent($tenant),
        ];
    }

    public function recent(Tenant $tenant): Collection
    {
        return OnlinePayment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('status', OnlinePaymentStatus::Pago)
            ->with(['appointment', 'clubCharge.membership.customer'])
            ->latest('paid_at')
            ->limit(10)
            ->get()
            ->map(fn (OnlinePayment $payment) => [
                'id' => $payment->id,
                'what' => $payment->appointment
                    ? $payment->appointment->customer_name.' · '.$payment->appointment->code
                    : 'Mensalidade · '.($payment->clubCharge?->membership?->customer?->name ?? 'assinatura'),
                'amount' => (float) $payment->amount,
                'fee' => $payment->fee !== null ? (float) $payment->fee : null,
                'net' => $payment->net_amount !== null ? (float) $payment->net_amount : null,
                'paid_at' => BrazilianDate::dateTime($payment->paid_at),
            ])
            ->values();
    }

    protected function applyToQuote(OnlinePayment $payment): void
    {
        $quote = QuoteRequest::query()->withoutGlobalScope('tenant')->with('tenant')->find($payment->quote_request_id);

        if (! $quote || ! $quote->status->holdsDeposit()) {
            $this->log('warning', 'quote.deposit_paid_out_of_time', ['payment' => $payment->id, 'quote' => $payment->quote_request_id, 'status' => $quote?->status?->label()]);

            return;
        }

        app(QuoteService::class)->confirmDeposit($quote, null);

        $this->log('info', 'quote.deposit_confirmed', ['payment' => $payment->id, 'quote' => $quote->id, 'tenant' => $quote->tenant_id]);
    }

    protected function applyToAppointment(OnlinePayment $payment): void
    {
        $appointment = Appointment::query()->withoutGlobalScope('tenant')->lockForUpdate()->find($payment->appointment_id);

        if (! $appointment || $appointment->status === AppointmentStatus::Cancelado) {
            $this->log('warning', 'payment.paid_after_cancel', ['payment' => $payment->id, 'tenant' => $payment->tenant_id, 'appointment' => $payment->appointment_id]);

            return;
        }

        $amount = (float) $payment->amount;
        $changes = ['payment_due_at' => null];

        if ($amount + 0.009 >= $appointment->amountToCharge()) {
            $changes['paid_at'] = now();
            $changes['payment_method'] = PaymentMethod::Pix;
        } else {
            $changes['deposit_paid'] = round((float) ($appointment->deposit_paid ?? 0) + $amount, 2);
        }

        if ($appointment->status === AppointmentStatus::Pendente) {
            $changes['status'] = AppointmentStatus::Confirmado;
        }

        $appointment->update($changes);

        $this->log('info', 'appointment.settled', [
            'payment' => $payment->id,
            'appointment' => $appointment->id,
            'tenant' => $appointment->tenant_id,
            'covered' => isset($changes['paid_at']) ? 'tudo' : 'sinal',
            'status' => $appointment->status->label(),
        ]);
    }

    protected function create(Tenant $tenant, array $data): OnlinePayment
    {
        try {
            $created = $this->gateway($tenant)->create($tenant->payment_credentials ?? [], [
                'amount' => $data['amount'],
                'description' => $data['description'],
                'reference' => $data['reference'],
                'payer_email' => $data['payer_email'] ?: config('payments.payer_email'),
                'expires_at' => $data['expires_at'],
            ]);
        } catch (PaymentGatewayException $exception) {
            $this->log('warning', 'payment.create_failed', [
                'tenant' => $tenant->id,
                'reference' => $data['reference'],
                'amount' => $data['amount'],
                'reason' => $exception->getMessage(),
            ]);

            throw ValidationException::withMessages(['payment' => $exception->getMessage()]);
        }

        $this->log('info', 'payment.created', [
            'tenant' => $tenant->id,
            'reference' => $data['reference'],
            'external_id' => $created['id'],
            'amount' => $data['amount'],
            'expires_at' => $data['expires_at']->toIso8601String(),
        ]);

        return OnlinePayment::query()->create([
            'tenant_id' => $tenant->id,
            'appointment_id' => $data['appointment_id'] ?? null,
            'quote_request_id' => $data['quote_request_id'] ?? null,
            'club_charge_id' => $data['club_charge_id'] ?? null,
            'gateway' => $tenant->payment_gateway,
            'external_id' => $created['id'],
            'status' => OnlinePaymentStatus::Pendente,
            'amount' => $data['amount'],
            'pix_code' => $created['code'],
            'expires_at' => $data['expires_at']->setTimezone(config('app.timezone')),
        ]);
    }

    protected function log(string $level, string $event, array $context = []): void
    {
        try {
            Log::channel('payments')->{$level}($event, array_filter($context, fn ($value) => $value !== null));
        } catch (\Throwable) {
        }
    }

    protected function openFor($query): ?OnlinePayment
    {
        $open = (clone $query)
            ->where('status', OnlinePaymentStatus::Pendente)
            ->where('expires_at', '>', now())
            ->latest()
            ->first();

        if (! $open) {
            return null;
        }

        $open = $this->sync($open);

        return $open->isOpen() ? $open : null;
    }

    protected function pixPayload(OnlinePayment $payment): ?array
    {
        if (! $payment->isOpen() || ! $payment->pix_code) {
            return null;
        }

        return [
            'code' => $payment->pix_code,
            'qr' => QrCode::svg($payment->pix_code, 260),
            'amount' => (float) $payment->amount,
            'expires_at' => $payment->expires_at->toIso8601String(),
        ];
    }
}
