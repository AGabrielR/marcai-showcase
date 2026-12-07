<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BusinessHour;
use App\Models\Location;
use App\Models\Professional;
use App\Models\ScheduleBlock;
use App\Models\Service;
use App\Models\Tenant;
use App\Support\BookingRelease;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class AvailabilityService
{
    public function versionKey(Tenant $tenant): string
    {
        return "tenant:{$tenant->id}:availability:version";
    }

    public function version(Tenant $tenant): int
    {
        return (int) Cache::rememberForever($this->versionKey($tenant), fn () => 1);
    }

    public function bumpVersion(Tenant $tenant): void
    {
        Cache::forever($this->versionKey($tenant), $this->version($tenant) + 1);
    }

    public function forgetDate(Tenant $tenant, string $date): void
    {
        Cache::forget($this->dayCacheKey($tenant, $date));
    }

    protected function dayCacheKey(Tenant $tenant, string $date): string
    {
        return "tenant:{$tenant->id}:v{$this->version($tenant)}:day2:{$date}";
    }

    public function dayGrid(Tenant $tenant, string $date): array
    {
        return Cache::remember($this->dayCacheKey($tenant, $date), 300, function () use ($tenant, $date) {
            return $this->buildDayGrid($tenant, $date);
        });
    }

    protected function buildDayGrid(Tenant $tenant, string $date): array
    {
        $day = CarbonImmutable::parse($date, $tenant->timezone);
        $interval = max(5, (int) $tenant->slot_interval_minutes);

        $ranges = BusinessHour::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->active()
            ->forWeekday($day->dayOfWeek)
            ->orderBy('opens_at')
            ->get();

        $blocks = [];

        foreach ($ranges as $index => $range) {
            $opens = $day->setTimeFromTimeString($range->opens_at);
            $closes = $day->setTimeFromTimeString($range->closes_at);

            if ($closes->lessThanOrEqualTo($opens)) {
                continue;
            }

            $slots = [];
            $cursor = $opens;

            while ($cursor->addMinutes($interval)->lessThanOrEqualTo($closes)) {
                $slots[] = $cursor->format('H:i');
                $cursor = $cursor->addMinutes($interval);
            }

            if ($slots !== []) {
                $blocks[] = [
                    'block' => $index,
                    'opens_at' => $opens->format('H:i'),
                    'closes_at' => $closes->format('H:i'),
                    'slots' => $slots,
                ];
            }
        }

        [$takenAll, $takenByLocation, $takenByProfessional, $counts] = $this->takenSlots($tenant, $date, $interval);

        return [
            'date' => $date,
            'weekday' => $day->dayOfWeek,
            'interval' => $interval,
            'blocks' => $blocks,
            'taken_all' => $takenAll,
            'taken_by_location' => $takenByLocation,
            'taken_by_professional' => $takenByProfessional,
            'counts_by_slot' => $counts,
            'closures' => $this->closures($tenant, $date),
        ];
    }

    protected function takenSlots(Tenant $tenant, string $date, int $interval): array
    {
        $appointments = Appointment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->onDate($date)
            ->blocking()
            ->get(['id', 'service_id', 'start_time', 'end_time', 'location_id', 'professional_id', 'travel_slots']);

        $classes = $tenant->sellsProducts() ? [] : $this->classServices($tenant);
        $all = [];
        $byLocation = [];
        $byProfessional = [];
        $counts = [];
        $day = CarbonImmutable::parse($date, $tenant->timezone);

        foreach ($appointments as $appointment) {
            $cursor = $day->setTimeFromTimeString($appointment->start_time)->subMinutes(((int) $appointment->travel_slots) * $interval);
            $end = $day->setTimeFromTimeString($appointment->end_time);
            $locationKey = $appointment->location_id ?: 0;
            $professionalKey = $appointment->professional_id ?: 0;
            $startSlot = substr($appointment->start_time, 0, 5);
            $counts[$startSlot] = ($counts[$startSlot] ?? 0) + 1;
            $occupant = isset($classes[$appointment->service_id])
                ? $this->classKey($appointment->service_id, $startSlot)
                : 'a'.$appointment->id;

            while ($cursor->lessThan($end)) {
                $slot = $cursor->format('H:i');
                $all[$slot][$occupant][] = $appointment->id;
                $byLocation[$locationKey][$slot][$occupant][] = $appointment->id;
                $byProfessional[$professionalKey][$slot][$occupant][] = $appointment->id;
                $cursor = $cursor->addMinutes($interval);
            }
        }

        return [$all, $byLocation, $byProfessional, $counts];
    }

    protected function classServices(Tenant $tenant): array
    {
        return Service::query()
            ->withoutGlobalScope('tenant')
            ->withTrashed()
            ->where('tenant_id', $tenant->id)
            ->where('capacity', '>', 1)
            ->get()
            ->filter(fn (Service $service) => $service->isClass())
            ->mapWithKeys(fn (Service $service) => [$service->id => $service->classCapacity()])
            ->all();
    }

    protected function classKey(int $serviceId, string $time): string
    {
        return "c{$serviceId}@{$time}";
    }

    protected function closures(Tenant $tenant, string $date): array
    {
        return ScheduleBlock::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->coveringDate($date)
            ->get()
            ->map(fn (ScheduleBlock $block) => [
                'location_id' => $block->location_id,
                'professional_id' => $block->professional_id,
                'from' => $block->windowStart(),
                'to' => $block->windowEnd(),
                'reason' => $block->reason ?: 'Fechado',
                'all_day' => $block->isAllDay(),
            ])
            ->values()
            ->all();
    }

    protected function closedFor(array $grid, ?Location $location, ?Professional $professional): array
    {
        $closures = array_filter(
            $grid['closures'] ?? [],
            fn (array $closure) => ($closure['location_id'] === null || $closure['location_id'] === $location?->id)
                && ($closure['professional_id'] === null || $closure['professional_id'] === $professional?->id)
        );

        if ($closures === []) {
            return [];
        }

        $closed = [];

        foreach ($grid['blocks'] as $block) {
            foreach ($block['slots'] as $time) {
                foreach ($closures as $closure) {
                    if ($time >= $closure['from'] && $time < $closure['to']) {
                        $closed[$time] = $closure['reason'];
                        break;
                    }
                }
            }
        }

        return $closed;
    }

    public function closureReasons(Tenant $tenant, string $date, ?Location $location = null, ?Professional $professional = null): array
    {
        return array_values(array_unique($this->closedFor($this->dayGrid($tenant, $date), $location, $professional)));
    }

    protected function takenFor(array $grid, ?Location $location, ?Professional $professional, array $ignore = []): array
    {
        $taken = match (true) {
            $professional !== null => $grid['taken_by_professional'][$professional->id] ?? [],
            $location !== null => $grid['taken_by_location'][$location->id] ?? [],
            default => $grid['taken_all'] ?? [],
        };

        if ($ignore === []) {
            return $taken;
        }

        foreach ($taken as $slot => $occupants) {
            foreach ($occupants as $key => $ids) {
                $left = array_values(array_diff($ids, $ignore));

                if ($left === []) {
                    unset($taken[$slot][$key]);
                } else {
                    $taken[$slot][$key] = $left;
                }
            }

            if ($taken[$slot] === []) {
                unset($taken[$slot]);
            }
        }

        return $taken;
    }

    public function slotsForService(
        Tenant $tenant,
        string $date,
        ?Service $service = null,
        ?Location $location = null,
        ?Professional $professional = null,
        int $travelSlots = 0,
        array $ignore = [],
        bool $enforceNotice = true
    ): array {
        if ($tenant->sellsProducts()) {
            return $this->windowsForOrders($tenant, $date);
        }

        $grid = $this->dayGrid($tenant, $date);
        $needed = $service ? max(1, (int) $service->slots) : 1;
        $capacity = $service ? $service->classCapacity() : 1;
        $taken = $this->takenFor($grid, $location, $professional, $ignore);
        $closed = $this->closedFor($grid, $location, $professional);
        $interval = $grid['interval'];

        $now = CarbonImmutable::now($tenant->timezone);
        $minStart = $now->addMinutes((int) $tenant->min_notice_minutes);
        $day = CarbonImmutable::parse($date, $tenant->timezone);

        $result = [];

        foreach ($grid['blocks'] as $block) {
            $slots = $block['slots'];
            $total = count($slots);

            foreach ($slots as $position => $time) {
                $startsAt = $day->setTimeFromTimeString($time);
                $available = true;
                $reason = null;
                $own = $capacity > 1 ? $this->classKey($service->id, $time) : null;
                $enrolled = $own ? count($taken[$time][$own] ?? []) : 0;

                if ($position + $needed > $total) {
                    $available = false;
                    $reason = 'Sem tempo suficiente antes do fechamento';
                }

                if ($available && $position < $travelSlots) {
                    $available = false;
                    $reason = 'Sem tempo para o deslocamento';
                }

                if ($available) {
                    for ($i = -$travelSlots; $i < $needed; $i++) {
                        $slot = $slots[$position + $i];

                        if (isset($closed[$slot])) {
                            $available = false;
                            $reason = $closed[$slot];
                            break;
                        }

                        if (array_diff_key($taken[$slot] ?? [], $own ? [$own => true] : []) !== []) {
                            $available = false;
                            $reason = 'Horário já reservado';
                            break;
                        }
                    }
                }

                if ($available && $own && $enrolled >= $capacity) {
                    $available = false;
                    $reason = 'Turma lotada';
                }

                if ($available && $enforceNotice && $startsAt->subMinutes($travelSlots * $interval)->lessThan($minStart)) {
                    $available = false;
                    $reason = 'Fora da antecedência mínima';
                }

                $result[] = [
                    'time' => $time,
                    'end_time' => $startsAt->addMinutes($needed * $interval)->format('H:i'),
                    'available' => $available,
                    'reason' => $reason,
                    ...($own ? ['capacity' => $capacity, 'enrolled' => $enrolled, 'remaining' => max(0, $capacity - $enrolled)] : []),
                ];
            }
        }

        return $result;
    }

    public function eligibleProfessionals(Tenant $tenant, ?Service $service = null, ?Location $location = null): Collection
    {
        if (! $tenant->usesProfessionals()) {
            return new Collection;
        }

        return Professional::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->active()
            ->atLocation($location?->id)
            ->forService($service?->id)
            ->ordered()
            ->get();
    }

    public function slotsForAnyProfessional(
        Tenant $tenant,
        string $date,
        ?Service $service = null,
        ?Location $location = null,
        int $travelSlots = 0,
        array $ignore = [],
        bool $enforceNotice = true,
        ?Collection $team = null
    ): array {
        $team ??= $this->eligibleProfessionals($tenant, $service, $location);

        if ($team->isEmpty()) {
            return $this->slotsForService($tenant, $date, $service, $location, null, $travelSlots, $ignore, $enforceNotice);
        }

        $lists = $team->map(fn (Professional $professional) => $this->slotsForService($tenant, $date, $service, $location, $professional, $travelSlots, $ignore, $enforceNotice))->all();

        return array_map(function (array $first, int $index) use ($lists) {
            $options = array_column($lists, $index);
            $free = array_values(array_filter($options, fn (array $slot) => $slot['available']));
            $merged = $free[0] ?? $first;

            if (isset($first['capacity'])) {
                $merged['capacity'] = array_sum(array_column($options, 'capacity'));
                $merged['enrolled'] = array_sum(array_column($options, 'enrolled'));
                $merged['remaining'] = array_sum(array_column($free, 'remaining'));
            }

            return $merged;
        }, $lists[0], array_keys($lists[0]));
    }

    public function calendar(
        Tenant $tenant,
        ?Service $service = null,
        ?Location $location = null,
        ?Professional $professional = null,
        ?int $days = null,
        int $travelSlots = 0,
        bool $anyProfessional = false
    ): array {
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
        $release = BookingRelease::for($tenant);
        $days = $days ?? (int) $today->diffInDays(CarbonImmutable::parse($release->showUntil, $tenant->timezone)) + 1;
        $calendar = [];
        $team = $anyProfessional ? $this->eligibleProfessionals($tenant, $service, $location) : null;

        for ($i = 0; $i < $days; $i++) {
            $day = $today->addDays($i);
            $date = $day->format('Y-m-d');
            $closed = ! $release->allows($date);
            $slots = match (true) {
                $closed => [],
                $anyProfessional => $this->slotsForAnyProfessional($tenant, $date, $service, $location, $travelSlots, team: $team),
                default => $this->slotsForService($tenant, $date, $service, $location, $professional, $travelSlots),
            };

            $calendar[] = [
                'date' => $date,
                'weekday' => $day->dayOfWeek,
                'day' => $day->format('d'),
                'month_label' => $this->monthLabel((int) $day->format('n')),
                'available_count' => count(array_filter($slots, fn ($slot) => $slot['available'])),
                'closed' => $closed,
            ];
        }

        return $calendar;
    }

    public function windowsForOrders(Tenant $tenant, string $date): array
    {
        $grid = $this->dayGrid($tenant, $date);
        $capacity = $tenant->windowCapacity();
        $counts = $grid['counts_by_slot'] ?? [];
        $closed = $this->closedFor($grid, null, null);
        $interval = $grid['interval'];

        $now = CarbonImmutable::now($tenant->timezone);
        $minStart = $now->addMinutes((int) $tenant->min_notice_minutes);
        $day = CarbonImmutable::parse($date, $tenant->timezone);

        $result = [];

        foreach ($grid['blocks'] as $block) {
            foreach ($block['slots'] as $time) {
                $startsAt = $day->setTimeFromTimeString($time);
                $used = $counts[$time] ?? 0;
                $unlimited = $capacity === null || $capacity === 0;
                $remaining = $unlimited ? null : max(0, $capacity - $used);

                $available = true;
                $reason = null;

                if (isset($closed[$time])) {
                    $available = false;
                    $reason = $closed[$time];
                }

                if ($available && ! $unlimited && $remaining === 0) {
                    $available = false;
                    $reason = 'Janela lotada';
                }

                if ($available && $startsAt->lessThan($minStart)) {
                    $available = false;
                    $reason = 'Fora da antecedência mínima';
                }

                $result[] = [
                    'time' => $time,
                    'end_time' => $startsAt->addMinutes($interval)->format('H:i'),
                    'available' => $available,
                    'reason' => $reason,
                    'used' => $used,
                    'remaining' => $remaining,
                ];
            }
        }

        return $result;
    }

    public function freeProfessionals(
        Tenant $tenant,
        Service $service,
        string $date,
        string $time,
        ?Location $location = null,
        int $travelSlots = 0,
        array $ignore = []
    ): Collection {
        return $this->eligibleProfessionals($tenant, $service, $location)
            ->filter(fn (Professional $professional) => $this->isSlotAvailable($tenant, $service, $date, $time, $location, $professional, $travelSlots, $ignore))
            ->values();
    }

    public function isSlotAvailable(
        Tenant $tenant,
        Service $service,
        string $date,
        string $time,
        ?Location $location = null,
        ?Professional $professional = null,
        int $travelSlots = 0,
        array $ignore = []
    ): bool {
        $slots = $this->slotsForService($tenant, $date, $service, $location, $professional, $travelSlots, $ignore);

        return (new Collection($slots))
            ->first(fn ($slot) => $slot['time'] === substr($time, 0, 5) && $slot['available']) !== null;
    }

    public function occupiedSlots(Tenant $tenant, \App\Models\Appointment $appointment): array
    {
        $interval = max(5, (int) $tenant->slot_interval_minutes);
        $day = CarbonImmutable::parse($appointment->scheduled_date->toDateString(), $tenant->timezone);
        $cursor = $day->setTimeFromTimeString($appointment->start_time)->subMinutes(((int) $appointment->travel_slots) * $interval);
        $end = $day->setTimeFromTimeString($appointment->end_time);
        $slots = [];

        while ($cursor->lessThan($end)) {
            $slots[] = $cursor->format('H:i');
            $cursor = $cursor->addMinutes($interval);
        }

        return $slots;
    }

    public function endTimeFor(Tenant $tenant, Service $service, string $time): string
    {
        $interval = max(5, (int) $tenant->slot_interval_minutes);
        $minutes = max(1, (int) $service->slots) * $interval;

        return CarbonImmutable::createFromFormat('H:i', substr($time, 0, 5))
            ->addMinutes($minutes)
            ->format('H:i:s');
    }

    protected function monthLabel(int $month): string
    {
        return [
            1 => 'Jan', 2 => 'Fev', 3 => 'Mar', 4 => 'Abr', 5 => 'Mai', 6 => 'Jun',
            7 => 'Jul', 8 => 'Ago', 9 => 'Set', 10 => 'Out', 11 => 'Nov', 12 => 'Dez',
        ][$month];
    }
}
