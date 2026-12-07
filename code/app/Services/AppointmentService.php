<?php

namespace App\Services;

use App\Enums\BookingChannel;
use App\Enums\AppointmentStatus;
use App\Enums\ServicePlace;
use App\Events\AppointmentCreated;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Professional;
use App\Models\QuoteRequest;
use App\Models\Service;
use App\Models\ServiceArea;
use App\Models\Tenant;
use App\Support\BrazilianDate;
use App\Support\Phone;
use App\Support\WhatsAppMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    public function __construct(
        protected AvailabilityService $availability,
        protected CustomerService $customers,
        protected ClubService $clubs,
        protected PromotionService $promotions,
    ) {}

    public function getAll(array $filters = []): Collection
    {
        return Appointment::query()
            ->with(['service', 'location', 'professional', 'items', 'clubMembership.plan', 'serviceArea', 'customer'])
            ->when(isset($filters['professional_id']), fn ($query) => $query->where('professional_id', $filters['professional_id']))
            ->when($filters['date'] ?? null, fn ($query, $date) => $query->onDate($date))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('scheduled_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('scheduled_date', '<=', $to))
            ->when(isset($filters['status']) && $filters['status'] !== null && $filters['status'] !== '', function ($query) use ($filters) {
                $query->where('status', (int) $filters['status']);
            })
            ->when($filters['search'] ?? null, function ($query, $search) {
                $query->where(function ($inner) use ($search) {
                    $inner->where('customer_name', 'like', "%{$search}%")
                        ->orWhere('customer_phone', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%");
                });
            })
            ->orderBy('scheduled_date')
            ->orderBy('start_time')
            ->get();
    }

    public function findOrFail(int $id): Appointment
    {
        return Appointment::with(['service', 'location', 'professional'])->findOrFail($id);
    }

    public function findByCode(string $code): ?Appointment
    {
        return Appointment::with(['service', 'location', 'professional', 'items'])->where('code', $code)->first();
    }

    public function create(array $data): Appointment
    {
        $tenant = app(\App\Support\TenantContext::class)->currentOrFail();

        return $this->book($tenant, $data);
    }

    public function book(Tenant $tenant, array $data, ?QuoteRequest $quote = null): Appointment
    {
        $service = $quote
            ? app(QuoteService::class)->sessionService($quote)
            : Service::query()
                ->where('tenant_id', $tenant->id)
                ->active()
                ->findOrFail($data['service_id']);

        if (! $quote && $service->requiresQuote()) {
            throw ValidationException::withMessages(['service_id' => 'Este serviço é feito por orçamento. Peça o orçamento antes de marcar.']);
        }

        $location = null;

        if ($tenant->usesLocations() && ! empty($data['location_id'])) {
            $location = Location::query()
                ->where('tenant_id', $tenant->id)
                ->active()
                ->findOrFail($data['location_id']);
        }

        $professional = null;

        if ($tenant->usesProfessionals() && ! empty($data['professional_id'])) {
            $professional = Professional::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->active()
                ->findOrFail($data['professional_id']);
        }

        $area = $quote ? null : $this->homeArea($tenant, $service, $data);
        $travelSlots = $area ? $area->travelSlots((int) $tenant->slot_interval_minutes) : 0;

        $date = $data['scheduled_date'];
        $time = substr($data['start_time'], 0, 5);

        $lock = Cache::lock("tenant:{$tenant->id}:booking:{$date}", 10);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'start_time' => 'Não foi possível reservar agora. Tente novamente em instantes.',
            ]);
        }

        try {
            $this->availability->forgetDate($tenant, $date);

            $autoAssigned = $professional === null
                && ! empty($data['any_professional'])
                && $tenant->allowsAnyProfessional()
                && $this->availability->eligibleProfessionals($tenant, $service, $location)->isNotEmpty();

            if ($autoAssigned) {
                $professional = app(ProfessionalAssigner::class)->pick($tenant, $service, $date, $time, $location, $travelSlots);
            }

            if (($autoAssigned && $professional === null) || ! $this->availability->isSlotAvailable($tenant, $service, $date, $time, $location, $professional, $travelSlots)) {
                throw ValidationException::withMessages([
                    'start_time' => $service->isClass()
                        ? 'Esta turma não tem mais vaga nesse horário. Escolha outro.'
                        : 'Este horário não está mais disponível. Escolha outro.',
                ]);
            }

            if ($service->isClass() && $this->alreadyInClass($tenant, $service, $date, $time, $location?->id, $professional?->id, $data['customer_phone'])) {
                throw ValidationException::withMessages([
                    'start_time' => 'Este telefone já tem vaga nessa turma.',
                ]);
            }

            $who = $this->customers->resolveDetailed(
                $tenant,
                $data['customer_phone'],
                $data['customer_name'],
                $data['customer_email'] ?? null
            );

            $attributes = [
                'tenant_id' => $tenant->id,
                'customer_id' => $who['customer']?->id,
                'customer_unsure' => $who['unsure'],
                'service_id' => $service->id,
                'location_id' => $location?->id,
                'professional_id' => $professional?->id,
                'auto_assigned' => $autoAssigned,
                'code' => $this->generateCode(),
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'],
                'customer_email' => $data['customer_email'] ?? null,
                'scheduled_date' => $date,
                'start_time' => $time.':00',
                'end_time' => $this->availability->endTimeFor($tenant, $service, $time),
                'slots' => $service->slots,
                'price' => $service->price,
                'status' => AppointmentStatus::Pendente,
                'channel' => BookingChannel::Site,
                'notes' => $data['notes'] ?? null,
                'quote_request_id' => $quote?->id,
                'service_area_id' => $area?->id,
                'travel_slots' => $travelSlots,
                'delivery_address' => $area ? $this->homeAddress($data) : null,
                'delivery_fee' => $area && $area->feeAmount() > 0 ? $area->feeAmount() : null,
            ];

            $appointment = DB::transaction(function () use ($quote, $tenant, $service, $date, $data, $attributes) {
                if ($quote) {
                    return Appointment::create($attributes);
                }

                $attributes = $this->withPromotion($tenant, $service, $date, $data['coupon'] ?? null, $attributes);

                if ($attributes['delivery_fee'] !== null && $attributes['price'] !== null) {
                    $attributes['price'] = round((float) $attributes['price'] + (float) $attributes['delivery_fee'], 2);
                }

                return tap(Appointment::create($attributes), fn (Appointment $created) => $this->clubs->cover($created));
            });

            $this->availability->forgetDate($tenant, $date);

            $appointment->load(['service', 'location', 'professional', 'items', 'tenant']);

            AppointmentCreated::dispatch($appointment);

            return $appointment;
        } finally {
            $lock->release();
        }
    }

    protected function alreadyInClass(Tenant $tenant, Service $service, string $date, string $time, ?int $locationId, ?int $professionalId, string $phone): bool
    {
        $wanted = Phone::normalize($phone);

        return Appointment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('service_id', $service->id)
            ->onDate($date)
            ->where('start_time', $time.':00')
            ->where('location_id', $locationId)
            ->where('professional_id', $professionalId)
            ->blocking()
            ->pluck('customer_phone')
            ->contains(fn (?string $existing) => $existing !== null && Phone::normalize($existing) === $wanted);
    }

    public function homeArea(Tenant $tenant, Service $service, array $data, bool $requireAddress = true): ?ServiceArea
    {
        if (! $tenant->usesHomeService()) {
            return null;
        }

        $place = $service->placeOrDefault();
        $atHome = $place === ServicePlace::Domicilio || ($place === ServicePlace::Escolha && filter_var($data['at_home'] ?? false, FILTER_VALIDATE_BOOLEAN));

        if (! $atHome) {
            return null;
        }

        $areas = ServiceArea::query()->withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->active();

        if (! (clone $areas)->exists()) {
            return null;
        }

        $area = $areas->find((int) ($data['service_area_id'] ?? 0));

        if (! $area) {
            throw ValidationException::withMessages(['service_area_id' => 'Escolha a sua região.']);
        }

        if ($requireAddress && blank($data['address'] ?? null)) {
            throw ValidationException::withMessages(['address' => 'Informe o endereço do atendimento.']);
        }

        return $area;
    }

    public function homeAddress(array $data): string
    {
        $address = trim((string) $data['address']);
        $reference = trim((string) ($data['address_reference'] ?? ''));

        return Str::limit($reference !== '' ? $address.' · Referência: '.$reference : $address, 250, '');
    }

    public function withPromotion(Tenant $tenant, Service $service, string $date, ?string $coupon, array $attributes): array
    {
        $deal = $service->price === null
            ? ($coupon ? $this->promotions->apply($tenant, [], $date, $coupon) : null)
            : $this->promotions->apply($tenant, [['service_id' => $service->id, 'total' => (float) $service->price]], $date, $coupon);

        if (! $deal) {
            return $attributes;
        }

        return array_merge($attributes, [
            'promotion_id' => $deal['promotion']->id,
            'discount' => $deal['discount'],
            'price' => round((float) $service->price - $deal['discount'], 2),
        ]);
    }

    public function reschedule(Appointment $appointment, array $data): Appointment
    {
        $tenant = $appointment->tenant;
        $service = $appointment->service;

        $date = $data['scheduled_date'];
        $time = substr($data['start_time'], 0, 5);
        $previousDate = $appointment->scheduled_date->toDateString();

        $location = $appointment->location;
        $professional = $appointment->professional;

        if (array_key_exists('professional_id', $data) && $tenant->usesProfessionals()) {
            $professional = $data['professional_id']
                ? Professional::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenant->id)
                    ->active()
                    ->findOrFail($data['professional_id'])
                : null;
        }

        if (array_key_exists('location_id', $data) && $tenant->usesLocations()) {
            $location = $data['location_id']
                ? Location::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenant->id)
                    ->active()
                    ->findOrFail($data['location_id'])
                : null;
        }

        $lock = Cache::lock("tenant:{$tenant->id}:booking:{$date}", 10);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'start_time' => 'Não foi possível reagendar agora. Tente novamente em instantes.',
            ]);
        }

        try {
            $this->availability->forgetDate($tenant, $date);

            $ignore = $appointment->scheduled_date->toDateString() === $date
                && $appointment->location_id === $location?->id
                && $appointment->professional_id === $professional?->id
                && $appointment->status->blocksSlot()
                    ? [$appointment->id]
                    : [];

            $free = $this->availability->isSlotAvailable($tenant, $service, $date, $time, $location, $professional, (int) $appointment->travel_slots, $ignore)
                || $this->isSameSlot($appointment, $date, $time, $location?->id, $professional?->id);

            if (! $free) {
                throw ValidationException::withMessages([
                    'start_time' => 'Este horário não está disponível. Escolha outro.',
                ]);
            }

            $appointment->update([
                'scheduled_date' => $date,
                'start_time' => $time.':00',
                'end_time' => $this->availability->endTimeFor($tenant, $service, $time),
                'location_id' => $location?->id,
                'professional_id' => $professional?->id,
                'status' => AppointmentStatus::Pendente,
            ]);

            $this->availability->forgetDate($tenant, $date);
            $this->availability->forgetDate($tenant, $previousDate);
            $this->clubs->reapply($appointment->refresh());

            return $appointment->refresh()->load(['service', 'location', 'professional', 'items', 'tenant']);
        } finally {
            $lock->release();
        }
    }

    public function swapCandidates(Appointment $appointment, string $date, ?int $professionalScope = null): Collection
    {
        $anchor = $this->minutesOf($appointment->start_time);
        $sameDay = $appointment->scheduled_date->toDateString() === $date;

        return Appointment::query()
            ->with(['service', 'professional'])
            ->onDate($date)
            ->whereKeyNot($appointment->id)
            ->whereIn('status', [AppointmentStatus::Pendente, AppointmentStatus::Confirmado])
            ->when($professionalScope !== null, fn ($query) => $query->where('professional_id', $professionalScope))
            ->orderBy('start_time')
            ->get()
            ->filter(fn (Appointment $other) => $this->swappable($other))
            ->sortBy(fn (Appointment $other) => $sameDay ? abs($this->minutesOf($other->start_time) - $anchor) : $this->minutesOf($other->start_time))
            ->values();
    }

    public function swap(Appointment $first, Appointment $second, bool $keepStatus): array
    {
        $tenant = $first->tenant;

        if ($first->is($second)) {
            throw ValidationException::withMessages(['with' => 'Escolha outro atendimento para trocar.']);
        }

        foreach ([$first, $second] as $appointment) {
            if (! $this->swappable($appointment)) {
                throw ValidationException::withMessages(['with' => 'Só dá para trocar atendimentos pendentes ou confirmados que não sejam de turma.']);
            }
        }

        $firstSlot = [$first->scheduled_date->toDateString(), substr($first->start_time, 0, 5)];
        $secondSlot = [$second->scheduled_date->toDateString(), substr($second->start_time, 0, 5)];

        if (min($firstSlot[0], $secondSlot[0]) < now($tenant->timezone)->toDateString()) {
            throw ValidationException::withMessages(['with' => 'Não dá para trocar com um atendimento de um dia que já passou.']);
        }

        $locks = [];

        foreach (collect([$firstSlot[0], $secondSlot[0]])->unique()->sort()->values() as $date) {
            $lock = Cache::lock("tenant:{$tenant->id}:booking:{$date}", 10);

            if (! $lock->get()) {
                foreach ($locks as $held) {
                    $held->release();
                }

                throw ValidationException::withMessages(['with' => 'Não foi possível trocar agora. Tente novamente em instantes.']);
            }

            $locks[] = $lock;
        }

        try {
            DB::transaction(function () use ($tenant, $first, $second, $firstSlot, $secondSlot, $keepStatus) {
                $this->forgetDates($tenant, $firstSlot[0], $secondSlot[0]);

                $this->moveTo($first, $secondSlot, [$first->id, $second->id], $keepStatus);
                $this->forgetDates($tenant, $firstSlot[0], $secondSlot[0]);

                $this->moveTo($second, $firstSlot, [$second->id], $keepStatus);
                $this->forgetDates($tenant, $firstSlot[0], $secondSlot[0]);

                $this->clubs->reapply($first->refresh());
                $this->clubs->reapply($second->refresh());
            });
        } finally {
            $this->forgetDates($tenant, $firstSlot[0], $secondSlot[0]);

            foreach ($locks as $held) {
                $held->release();
            }
        }

        return [
            $first->refresh()->load(['service', 'professional', 'tenant']),
            $second->refresh()->load(['service', 'professional', 'tenant']),
        ];
    }

    protected function moveTo(Appointment $appointment, array $slot, array $ignore, bool $keepStatus): void
    {
        [$date, $time] = $slot;
        $tenant = $appointment->tenant;

        $slots = $this->availability->slotsForService($tenant, $date, $appointment->service, $appointment->location, $appointment->professional, (int) $appointment->travel_slots, $ignore, false);
        $found = collect($slots)->firstWhere('time', $time);

        if (! $found || ! $found['available']) {
            $reason = $found ? Str::lcfirst($found['reason'] ?? 'horário indisponível') : 'fora do horário de atendimento';

            throw ValidationException::withMessages([
                'with' => "{$appointment->customer_name} ({$appointment->service->name}) não cabe às {$time} de ".BrazilianDate::date(CarbonImmutable::parse($date)).": {$reason}.",
            ]);
        }

        $appointment->update([
            'scheduled_date' => $date,
            'start_time' => $time.':00',
            'end_time' => $this->availability->endTimeFor($tenant, $appointment->service, $time),
            'reminded_at' => null,
            ...($keepStatus ? [] : ['status' => AppointmentStatus::Pendente]),
        ]);
    }

    protected function swappable(Appointment $appointment): bool
    {
        return $appointment->service
            && ! $appointment->tenant->sellsProducts()
            && ! $appointment->service->isClass()
            && in_array($appointment->status, [AppointmentStatus::Pendente, AppointmentStatus::Confirmado], true);
    }

    protected function forgetDates(Tenant $tenant, string ...$dates): void
    {
        foreach (array_unique($dates) as $date) {
            $this->availability->forgetDate($tenant, $date);
        }
    }

    protected function minutesOf(string $time): int
    {
        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }

    protected function isSameSlot(Appointment $appointment, string $date, string $time, ?int $locationId, ?int $professionalId): bool
    {
        return $appointment->scheduled_date->toDateString() === $date
            && substr($appointment->start_time, 0, 5) === $time
            && $appointment->location_id === $locationId
            && $appointment->professional_id === $professionalId;
    }

    public function update(Appointment $appointment, array $data): Appointment
    {
        $appointment->update($data);

        if (config('payments.online') && $appointment->status === AppointmentStatus::Cancelado && $appointment->wasChanged('status')) {
            app(OnlinePaymentService::class)->cancelOpen($appointment);
        }

        if ($appointment->status === AppointmentStatus::Concluido && $appointment->wasChanged('status') && $appointment->club_charge_id) {
            $this->warnRenewal($appointment);
        }

        $this->availability->forgetDate($appointment->tenant, $appointment->scheduled_date->toDateString());

        return $appointment->refresh();
    }

    protected function warnRenewal(Appointment $appointment): void
    {
        $package = \App\Models\ClubCharge::query()->withoutGlobalScope('tenant')->find($appointment->club_charge_id);

        if ($package && $this->clubs->warnRenewal($package)) {
            \App\Events\ClubAlert::dispatch($appointment->tenant, renewals: [$appointment->customer?->name ?? $appointment->customer_name]);
        }
    }

    public function updateStatus(Appointment $appointment, AppointmentStatus $status): Appointment
    {
        return $this->update($appointment, ['status' => $status]);
    }

    public function delete(Appointment $appointment): void
    {
        $tenant = $appointment->tenant;
        $date = $appointment->scheduled_date->toDateString();

        $appointment->delete();
        $this->availability->forgetDate($tenant, $date);
    }

    public function agendaForDate(Tenant $tenant, string $date, ?Location $location = null, ?Professional $professional = null): array
    {
        $grid = $this->availability->dayGrid($tenant, $date);

        $appointments = Appointment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->onDate($date)
            ->when($location, function ($query) use ($location) {
                $query->where(function ($inner) use ($location) {
                    $inner->where('location_id', $location->id)
                        ->orWhereNull('location_id');
                });
            })
            ->when($professional, fn ($query) => $query->where('professional_id', $professional->id))
            ->with(['service', 'location', 'professional', 'items', 'clubMembership.plan', 'customer'])
            ->orderBy('start_time')
            ->get()
            ->groupBy(fn (Appointment $appointment) => substr($appointment->start_time, 0, 5));

        $capacity = $tenant->windowCapacity();
        $rows = [];
        $covered = [];
        $travel = [];

        foreach ($appointments->flatten() as $appointment) {
            if (! $appointment->travel_slots || ! $appointment->status->blocksSlot()) {
                continue;
            }

            $start = substr($appointment->start_time, 0, 5);

            foreach ($this->availability->occupiedSlots($tenant, $appointment) as $slot) {
                if ($slot >= $start) {
                    break;
                }

                $travel[$slot] = [
                    'customer_name' => $appointment->customer_name,
                    'area' => $appointment->serviceArea?->name,
                    'starts_at' => $start,
                ];
            }
        }

        foreach ($grid['blocks'] as $block) {
            foreach ($block['slots'] as $time) {
                if (isset($covered[$time])) {
                    continue;
                }

                $atSlot = $appointments->get($time, new Collection());

                if (! $tenant->sellsProducts()) {
                    foreach ($atSlot as $appointment) {
                        $day = CarbonImmutable::parse($date, $tenant->timezone);
                        $cursor = $day->setTimeFromTimeString($appointment->start_time);
                        $end = $day->setTimeFromTimeString($appointment->end_time);

                        while ($cursor->lessThan($end)) {
                            $covered[$cursor->format('H:i')] = true;
                            $cursor = $cursor->addMinutes($grid['interval']);
                        }
                    }
                }

                $rows[] = [
                    'time' => $time,
                    'classes' => $this->classesAt($atSlot),
                    'travel' => $atSlot->isEmpty() ? ($travel[$time] ?? null) : null,
                    'appointments' => $atSlot->map(fn (Appointment $appointment) => $this->formatForPanel($appointment))->values()->all(),
                    'capacity' => $capacity ?: null,
                    'remaining' => $capacity ? max(0, $capacity - $atSlot->count()) : null,
                ];
            }
        }

        return [
            'date' => $date,
            'interval' => $grid['interval'],
            'closed' => $grid['blocks'] === [],
            'rows' => $rows,
            'total' => $appointments->flatten()->count(),
            'location_id' => $location?->id,
            'professional_id' => $professional?->id,
            'is_orders' => $tenant->sellsProducts(),
        ];
    }

    protected function classesAt(Collection $appointments): array
    {
        return $appointments
            ->filter(fn (Appointment $appointment) => $appointment->service?->isClass() && $appointment->status->blocksSlot())
            ->groupBy(fn (Appointment $appointment) => $appointment->service_id.'-'.$appointment->professional_id.'-'.$appointment->location_id)
            ->map(function (Collection $group) {
                $first = $group->first();
                $capacity = $first->service->classCapacity();

                return [
                    'service' => $first->service->name,
                    'professional' => $first->professional?->name,
                    'location' => $first->location?->name,
                    'enrolled' => $group->count(),
                    'capacity' => $capacity,
                    'remaining' => max(0, $capacity - $group->count()),
                ];
            })
            ->values()
            ->all();
    }

    public function metrics(Tenant $tenant, ?int $professionalId = null): array
    {
        $today = now($tenant->timezone)->toDateString();

        $scoped = fn () => Appointment::where('tenant_id', $tenant->id)
            ->when($professionalId !== null, fn ($query) => $query->where('professional_id', $professionalId));

        return [
            'today' => $scoped()->onDate($today)->blocking()->count(),
            'pending' => $scoped()->upcoming()->where('status', AppointmentStatus::Pendente->value)->count(),
            'upcoming' => $scoped()->upcoming()->blocking()->count(),
            'services' => Service::where('tenant_id', $tenant->id)->active()->count(),
        ];
    }

    public function format(Appointment $appointment): array
    {
        return [
            'id' => $appointment->id,
            'code' => $appointment->code,
            'customer_name' => $appointment->customer_name,
            'customer_phone' => $appointment->customer_phone,
            'customer_email' => $appointment->customer_email,
            'scheduled_date' => $appointment->scheduled_date->toDateString(),
            'start_time' => substr($appointment->start_time, 0, 5),
            'end_time' => substr($appointment->end_time, 0, 5),
            'slots' => $appointment->slots,
            'price' => $appointment->price,
            'discount' => $appointment->discount,
            'promotion' => $appointment->promotion_id ? $appointment->promotion?->name : null,
            'notes' => $appointment->notes,
            'status' => [
                'value' => $appointment->status->value,
                'label' => $appointment->status->label(),
                'color' => $appointment->status->color(),
            ],
            'service' => $appointment->service ? [
                'id' => $appointment->service->id,
                'name' => $appointment->service->name,
                'color' => $appointment->service->color,
                'slots' => $appointment->service->slots,
                'is_class' => $appointment->service->isClass(),
            ] : null,
            'whatsapp_url' => WhatsAppMessage::linkFor($appointment),
            'paid_at' => BrazilianDate::dateTime($appointment->paid_at),
            'payment_method' => $appointment->payment_method ? [
                'value' => $appointment->payment_method->value,
                'label' => $appointment->payment_method->label(),
            ] : null,
            'series_id' => $appointment->series_id,
            'fulfillment' => $appointment->fulfillment ? [
                'value' => $appointment->fulfillment->value,
                'label' => $appointment->fulfillment->label(),
            ] : null,
            'delivery_address' => $appointment->delivery_address,
            'delivery_fee' => $appointment->delivery_fee,
            'at_home' => $appointment->atHome(),
            'service_area' => $appointment->atHome() ? $appointment->serviceArea?->name : null,
            'travel_minutes' => $appointment->atHome() ? (int) $appointment->travel_slots * max(5, (int) ($appointment->tenant?->slot_interval_minutes ?? 30)) : 0,
            'map_url' => $appointment->atHome() && $appointment->delivery_address
                ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode(Str::before($appointment->delivery_address, ' · Referência:'))
                : null,
            'items' => $appointment->relationLoaded('items')
                ? $appointment->items->map(fn ($item) => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'total' => $item->total,
                ])->values()
                : [],
            'location' => $appointment->location ? [
                'id' => $appointment->location->id,
                'name' => $appointment->location->name,
                'address' => $appointment->location->address,
                'reference' => $appointment->location->reference,
            ] : null,
            'professional' => $appointment->professional ? [
                'id' => $appointment->professional->id,
                'name' => $appointment->professional->name,
                'role' => $appointment->professional->role,
                'color' => $appointment->professional->color,
                'photo_url' => $appointment->professional->photo_url,
            ] : null,
        ];
    }

    public function formatCollection(Collection $appointments): array
    {
        return $appointments->map(fn (Appointment $appointment) => $this->format($appointment))->all();
    }

    public function formatForPanel(Appointment $appointment): array
    {
        $membership = $appointment->club_membership_id ? $appointment->clubMembership : null;
        $items = $appointment->relationLoaded('items') ? $appointment->items : $appointment->items()->get();

        return $this->format($appointment) + [
            'auto_assigned' => (bool) $appointment->auto_assigned,
            'in_class' => (bool) $appointment->service?->isClass(),
            'amount_due' => $appointment->amountDue(),
            'deposit_paid' => $appointment->deposit_paid !== null ? (float) $appointment->deposit_paid : null,
            'club' => $membership ? [
                'membership_id' => $membership->id,
                'plan' => $membership->plan?->name,
                'amount' => (float) $appointment->club_amount,
                'items_covered' => (int) $items->sum('club_quantity'),
                'items_total' => (int) $items->sum('quantity'),
                'schedule' => $membership->plan?->scheduleLabel(),
                'outside_schedule' => $membership->plan !== null && ! $membership->plan->allows(
                    CarbonImmutable::parse($appointment->scheduled_date->toDateString()),
                    $appointment->start_time,
                    $appointment->end_time,
                ),
            ] : null,
            'can_use_club' => ! $membership && $appointment->customer_id !== null,
            'package_unpaid' => $appointment->club_charge_id
                && \App\Models\ClubCharge::query()->withoutGlobalScope('tenant')->whereKey($appointment->club_charge_id)->whereNull('paid_at')->exists(),
            'fixed_slot' => $appointment->club_standing_order_id && $appointment->service_id && ! $appointment->tenant?->sellsProducts() ? [
                'awaiting_payment' => $appointment->status === AppointmentStatus::Pendente,
            ] : null,
            'customer_id' => $appointment->customer_id,
            'customer_notes' => auth()->user()?->isCliente() && $appointment->customer_id ? $appointment->customer?->notes : null,
            'customer_unsure' => (bool) $appointment->customer_unsure,
            'online_payment' => config('payments.online') ? app(OnlinePaymentService::class)->forPanel($appointment) : null,
            'deposit' => app(DepositService::class)->panelState($appointment),
            'payment_due' => $appointment->payment_due_at && ! $appointment->paid_at
                ? $appointment->payment_due_at->setTimezone($appointment->tenant?->timezone ?? config('app.timezone'))->format('H:i')
                : null,
        ];
    }

    public function formatCollectionForPanel(Collection $appointments): array
    {
        return $appointments->map(fn (Appointment $appointment) => $this->formatForPanel($appointment))->all();
    }

    protected function generateCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (Appointment::withoutGlobalScope('tenant')->where('code', $code)->withTrashed()->exists());

        return $code;
    }
}
