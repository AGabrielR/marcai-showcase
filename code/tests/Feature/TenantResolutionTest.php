<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TenantTestCase;

class TenantResolutionTest extends TenantTestCase
{
    use RefreshDatabase;

    public function test_central_domain_renders_welcome_page(): void
    {
        $this->makeTenant();

        $this->get('http://localhost/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Central/Welcome'));
    }

    public function test_subdomain_resolves_tenant_booking_page(): void
    {
        $tenant = $this->makeTenant();
        $this->makeService($tenant);

        $this->get($this->tenantUrl($tenant))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PublicSite/Booking')
                ->where('tenant.name', $tenant->name));
    }

    public function test_hyphenated_host_resolves_tenant(): void
    {
        $tenant = $this->makeTenant();

        $this->get('http://'.$tenant->slug.'-localhost/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('PublicSite/Booking'));
    }

    public function test_unknown_subdomain_returns_not_found(): void
    {
        $this->get('http://inexistente.localhost/')
            ->assertNotFound()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/TenantNotFound'));
    }

    public function test_inactive_tenant_is_blocked(): void
    {
        $tenant = $this->makeTenant(['active' => false]);

        $this->get($this->tenantUrl($tenant))
            ->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/TenantInactive'));
    }

    public function test_admin_routes_are_not_available_on_tenant_host(): void
    {
        $tenant = $this->makeTenant();

        $this->actingAs($this->makeOwner($tenant))
            ->get($this->tenantUrl($tenant, '/admin/dashboard'))
            ->assertNotFound();
    }

    public function test_panel_routes_are_not_available_on_central_host(): void
    {
        $tenant = $this->makeTenant();

        $this->actingAs($this->makeOwner($tenant))
            ->get('http://localhost/painel/dashboard')
            ->assertNotFound();
    }
}
