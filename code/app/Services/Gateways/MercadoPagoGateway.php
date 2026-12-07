<?php

namespace App\Services\Gateways;

use App\Contracts\PixGateway;
use App\Exceptions\PaymentGatewayException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MercadoPagoGateway implements PixGateway
{
    public const PAID = ['processed'];

    public const PENDING = ['created', 'action_required', 'processing'];

    public const MIN_EXPIRATION_MINUTES = 30;

    public function account(array $credentials): string
    {
        $token = (string) ($credentials['access_token'] ?? '');

        if (str_starts_with($token, 'TEST-')) {
            throw new PaymentGatewayException('Esse é o Access Token de teste. Use o de produção, que começa com APP_USR-.');
        }

        if (preg_match('/^APP_USR-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $token)) {
            throw new PaymentGatewayException('Essa é a Public Key. Copie o Access Token, que fica logo abaixo dela nas credenciais de produção e é bem mais longo.');
        }

        if (! str_starts_with($token, 'APP_USR-')) {
            throw new PaymentGatewayException('O Access Token de produção começa com APP_USR- e é o mais longo das credenciais. Client ID e Client Secret não servem aqui.');
        }

        $response = $this->call($credentials, 'GET', '/users/me');

        if ($response->successful()) {
            $data = $response->json();

            return trim((string) ($data['nickname'] ?? $data['email'] ?? $data['id'] ?? 'Conta Mercado Pago'));
        }

        $check = $this->call($credentials, 'GET', '/v1/payment_methods');


        if ($check->successful()) {
            return 'Conta Mercado Pago';
        }

        if (in_array($check->status(), [401, 403], true)) {
            throw new PaymentGatewayException('O Mercado Pago não aceitou esse Access Token. Use o Access Token de produção da aplicação (começa com APP_USR-), não a Public Key, e copie inteiro.');
        }

        $this->guard($check);

        return 'Conta Mercado Pago';
    }

    public function create(array $credentials, array $charge): array
    {
        $amount = number_format(round((float) $charge['amount'], 2), 2, '.', '');
        $minutes = max(self::MIN_EXPIRATION_MINUTES, (int) ceil(CarbonImmutable::now()->diffInSeconds($charge['expires_at'], false) / 60));

        $body = [
            'type' => 'online',
            'processing_mode' => 'automatic',
            'total_amount' => $amount,
            'external_reference' => $charge['reference'],
            'description' => Str::limit($charge['description'], 240, ''),
            'transactions' => [
                'payments' => [[
                    'amount' => $amount,
                    'payment_method' => ['id' => 'pix', 'type' => 'bank_transfer'],
                    'expiration_time' => 'PT'.$minutes.'M',
                ]],
            ],
            'payer' => ['email' => $charge['payer_email']],
        ];

        $response = $this->call($credentials, 'POST', '/v1/orders', $body, [
            'reference' => $charge['reference'],
            'amount' => $amount,
            'expiration_minutes' => $minutes,
        ]);

        $this->guard($response);

        $data = $response->json();
        $code = data_get($data, 'transactions.payments.0.payment_method.qr_code');

        if (! isset($data['id']) || ! $code) {
            throw new PaymentGatewayException('O Mercado Pago não devolveu o código do Pix. Tente de novo em instantes.');
        }

        return [
            'id' => (string) $data['id'],
            'code' => $code,
        ];
    }

    public function fetch(array $credentials, string $id): array
    {
        $response = $this->call($credentials, 'GET', '/v1/orders/'.rawurlencode($id));

        $this->guard($response);

        $data = $response->json();
        $status = (string) ($data['status'] ?? '');
        $paid = in_array($status, self::PAID, true);
        $amount = (float) ($data['total_paid_amount'] ?? $data['total_amount'] ?? 0);
        $fee = $paid ? $this->fee($credentials, $this->paymentNumber($data)) : null;

        return [
            'status' => match (true) {
                $paid => 'paid',
                in_array($status, self::PENDING, true) => 'pending',
                default => 'cancelled',
            },
            'amount' => $amount,
            'fee' => $fee,
            'net' => $fee !== null ? round($amount - $fee, 2) : null,
            'paid_at' => $paid && ! empty($data['last_updated_date']) ? CarbonImmutable::parse($data['last_updated_date']) : null,
            'reference' => $data['external_reference'] ?? null,
        ];
    }

    public function preference(array $credentials, array $data): array
    {
        $amount = round((float) $data['amount'], 2);

        $response = $this->call($credentials, 'POST', '/checkout/preferences', [
            'items' => [[
                'id' => $data['reference'],
                'title' => Str::limit($data['description'], 240, ''),
                'quantity' => 1,
                'currency_id' => 'BRL',
                'unit_price' => $amount,
            ]],
            'external_reference' => $data['reference'],
            'payment_methods' => [
                'installments' => (int) $data['installments'],
                'excluded_payment_types' => [['id' => 'ticket'], ['id' => 'atm']],
            ],
            'back_urls' => ['success' => $data['back_url'], 'pending' => $data['back_url'], 'failure' => $data['back_url']],
            'auto_return' => 'approved',
            'notification_url' => $data['notification_url'],
            'statement_descriptor' => 'MARCAI',
        ], [
            'reference' => $data['reference'],
            'amount' => $amount,
            'installments' => (int) $data['installments'],
        ]);

        $this->guard($response);

        $url = $response->json('init_point');

        if (! $url) {
            throw new PaymentGatewayException('O Mercado Pago não devolveu o link de pagamento. Tente de novo em instantes.');
        }

        return ['id' => (string) $response->json('id'), 'url' => $url];
    }

    public function payment(array $credentials, string $id): array
    {
        $response = $this->call($credentials, 'GET', '/v1/payments/'.rawurlencode($id), null, ['payment' => $id]);

        $this->guard($response);

        $data = $response->json();

        return [
            'status' => match ((string) ($data['status'] ?? '')) {
                'approved' => 'paid',
                'pending', 'in_process', 'authorized' => 'pending',
                default => 'cancelled',
            },
            'amount' => (float) ($data['transaction_amount'] ?? 0),
            'reference' => $data['external_reference'] ?? null,
            'method' => (string) ($data['payment_type_id'] ?? ''),
            'paid_at' => ! empty($data['date_approved']) ? CarbonImmutable::parse($data['date_approved']) : null,
        ];
    }

    public function preapproval(array $credentials, array $data): array
    {
        $amount = round((float) $data['amount'], 2);

        $response = $this->call($credentials, 'POST', '/preapproval', [
            'reason' => Str::limit($data['description'], 240, ''),
            'external_reference' => $data['reference'],
            'payer_email' => $data['payer_email'],
            'back_url' => $data['back_url'],
            'status' => 'pending',
            'auto_recurring' => array_filter([
                'frequency' => (int) $data['months'],
                'frequency_type' => 'months',
                'transaction_amount' => $amount,
                'currency_id' => 'BRL',
                'start_date' => $data['start_date'] ?? null,
            ]),
        ], [
            'reference' => $data['reference'],
            'amount' => $amount,
            'months' => (int) $data['months'],
        ]);

        $this->guard($response);

        $url = $response->json('init_point');

        if (! $url || ! $response->json('id')) {
            throw new PaymentGatewayException('O Mercado Pago não devolveu o link da renovação automática. Tente de novo em instantes.');
        }

        return ['id' => (string) $response->json('id'), 'url' => $url];
    }

    public function preapprovalStatus(array $credentials, string $id): array
    {
        $response = $this->call($credentials, 'GET', '/preapproval/'.rawurlencode($id), null, ['preapproval' => $id]);

        $this->guard($response);

        return [
            'id' => (string) $response->json('id'),
            'status' => (string) $response->json('status'),
            'reference' => $response->json('external_reference'),
        ];
    }

    public function authorizedPayment(array $credentials, string $id): array
    {
        $response = $this->call($credentials, 'GET', '/authorized_payments/'.rawurlencode($id), null, ['authorized_payment' => $id]);

        $this->guard($response);

        $data = $response->json();
        $paymentStatus = (string) data_get($data, 'payment.status', '');

        return [
            'preapproval' => (string) ($data['preapproval_id'] ?? ''),
            'status' => match (true) {
                $paymentStatus === 'approved' => 'paid',
                in_array($paymentStatus, ['rejected', 'cancelled', 'refunded'], true) => 'cancelled',
                default => 'pending',
            },
            'amount' => (float) ($data['transaction_amount'] ?? 0),
            'payment' => (string) data_get($data, 'payment.id', $id),
        ];
    }

    public function cancelPreapproval(array $credentials, string $id): void
    {
        $response = $this->call($credentials, 'PUT', '/preapproval/'.rawurlencode($id), ['status' => 'cancelled'], ['preapproval' => $id]);

        $this->guard($response);
    }

    public function cancel(array $credentials, string $id): void
    {
        $response = $this->call($credentials, 'POST', '/v1/orders/'.rawurlencode($id).'/cancel', []);

        if ($response->successful() || $response->status() === 409) {
            return;
        }

        $this->guard($response);
    }

    public function validNotification(array $credentials, string $id, ?string $signature, ?string $requestId): bool
    {
        $secret = $credentials['webhook_secret'] ?? null;

        if (! $secret) {
            return true;
        }

        $parts = [];

        foreach (explode(',', (string) $signature) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, null);
            $parts[$key] = $value;
        }

        if (empty($parts['ts']) || empty($parts['v1'])) {
            return false;
        }

        foreach (array_unique([$id, Str::lower($id)]) as $candidate) {
            $manifest = 'id:'.$candidate.';'.($requestId ? 'request-id:'.$requestId.';' : '').'ts:'.$parts['ts'].';';

            if (hash_equals(hash_hmac('sha256', $manifest, $secret), (string) $parts['v1'])) {
                return true;
            }
        }

        return false;
    }

    protected function paymentNumber(array $order): string
    {
        $reference = (string) data_get($order, 'transactions.payments.0.reference_id', '');

        if (preg_match('/^\d+$/', $reference)) {
            return $reference;
        }

        preg_match('#/payments/(\d+)/#', (string) data_get($order, 'transactions.payments.0.payment_method.ticket_url', ''), $match);

        return $match[1] ?? '';
    }

    protected function fee(array $credentials, string $paymentId): ?float
    {
        if (! preg_match('/^\d+$/', $paymentId)) {
            return null;
        }

        try {
            $response = $this->call($credentials, 'GET', '/v1/payments/'.$paymentId);

            if (! $response->successful()) {
                return null;
            }

            return round(collect($response->json('fee_details') ?? [])->sum(fn ($fee) => (float) ($fee['amount'] ?? 0)), 2);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('mercadopago.fee_unavailable', ['payment' => $paymentId, 'reason' => $exception->getMessage()]);

            return null;
        }
    }

    protected function client(array $credentials): PendingRequest
    {
        $token = $credentials['access_token'] ?? null;

        if (! $token) {
            throw new PaymentGatewayException('O negócio ainda não conectou a conta do Mercado Pago.');
        }

        return Http::baseUrl(rtrim((string) config('payments.mercadopago.base_url'), '/'))
            ->withToken($token)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    protected function call(array $credentials, string $method, string $path, ?array $body = null, array $context = []): Response
    {
        $started = microtime(true);
        $client = $this->client($credentials);

        if ($method === 'POST') {
            $client = $client->withHeaders(['X-Idempotency-Key' => (string) Str::uuid()]);
        }

        try {
            $response = match ($method) {
                'POST' => $client->post($path, $body ?? []),
                'PUT' => $client->put($path, $body ?? []),
                default => $client->get($path),
            };
        } catch (ConnectionException $exception) {
            Log::channel('payments')->error('mercadopago.unreachable', $context + [
                'method' => $method,
                'path' => $path,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'reason' => Str::limit($exception->getMessage(), 200),
            ]);

            throw new PaymentGatewayException('Não foi possível falar com o Mercado Pago agora. Tente de novo em instantes.');
        }

        $entry = $context + [
            'method' => $method,
            'path' => $path,
            'status' => $response->status(),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'order' => $response->json('id'),
            'order_status' => $response->json('status'),
            'request_id' => $response->header('x-request-id') ?: null,
        ];

        if ($response->successful()) {
            Log::channel('payments')->info('mercadopago.call', array_filter($entry, fn ($value) => $value !== null && ! is_array($value)));
        } else {
            Log::channel('payments')->warning('mercadopago.refused', $entry + [
                'errors' => Str::limit((string) json_encode($response->json('errors') ?? $response->json('message') ?? $response->json('error') ?? $response->body()), 800),
            ]);
        }

        return $response;
    }

    protected function guard(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new PaymentGatewayException('O Mercado Pago recusou a conta conectada. O dono do negócio precisa conectar de novo.');
        }

        throw new PaymentGatewayException('O Mercado Pago não respondeu como esperado. Tente de novo em instantes.');
    }
}
