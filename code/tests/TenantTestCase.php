<?php

namespace Tests;

use App\Models\BusinessHour;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;

abstract class TenantTestCase extends TestCase
{
    protected function makeTenant(array $attributes = []): Tenant
    {
        $tenant = Tenant::factory()->create(array_merge([
            'slug' => 'barbearia',
            'slot_interval_minutes' => 30,
            'min_notice_minutes' => 0,
        ], $attributes));

        foreach (range(0, 6) as $weekday) {
            BusinessHour::factory()->create([
                'tenant_id' => $tenant->id,
                'weekday' => $weekday,
                'opens_at' => '09:00:00',
                'closes_at' => '18:00:00',
            ]);
        }

        return $tenant;
    }

    protected function makeService(Tenant $tenant, int $slots = 1, array $attributes = []): Service
    {
        return Service::factory()->slots($slots)->create(array_merge([
            'tenant_id' => $tenant->id,
        ], $attributes));
    }

    protected function makeOwner(Tenant $tenant, array $attributes = []): User
    {
        return User::factory()->ofTenant($tenant)->create($attributes);
    }

    protected function tenantUrl(Tenant $tenant, string $path = '/'): string
    {
        return 'http://'.$tenant->slug.'.localhost'.$path;
    }

    protected function nextWeekday(int $weekday = 1): string
    {
        return CarbonImmutable::now()->addDays(3)->next($weekday)->toDateString();
    }
}
