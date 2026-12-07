# Selected source code

[Back to the case study](../README.md)

These are unedited files from the private repository, picked to show the parts that carry the design. They keep their original paths, so `code/app/Services/AvailabilityService.php` is `app/Services/AvailabilityService.php` in the app. They do not run on their own: models, migrations, controllers, Vue pages and config stay private. User-facing strings are in Brazilian Portuguese because the product is; code is in English.

## Multi-tenancy

| File | What to look at |
|---|---|
| [bootstrap/app.php](bootstrap/app.php) | `ResolveTenant` is **prepended** to the web group, so the tenant exists before `SubstituteBindings` runs ([decision 1](../docs/decisions.md)) |
| [app/Http/Middleware/ResolveTenant.php](app/Http/Middleware/ResolveTenant.php) | Tenant resolved from the host, never from the request body |
| [app/Support/TenantContext.php](app/Support/TenantContext.php) | Request-scoped holder with `currentOrFail()` |
| [app/Models/Concerns/BelongsToTenant.php](app/Models/Concerns/BelongsToTenant.php) | Global scope plus `tenant_id` filled on create |
| [routes/channels.php](routes/channels.php) | Private Reverb channels check both the tenant of the host and the user's tenant |

## Availability and booking

| File | What to look at |
|---|---|
| [app/Services/AvailabilityService.php](app/Services/AvailabilityService.php) | `dayGrid()` cached under a versioned key; `bumpVersion()` drops a tenant's whole cache, `forgetDate()` drops one day; multi-slot services, per-location and per-professional occupancy |
| [app/Services/AppointmentService.php](app/Services/AppointmentService.php) | `book()`, `reschedule()` and `swap()` take `Cache::lock("tenant:{id}:booking:{date}")` and re-check the slot inside the lock |

## Payment gateway

| File | What to look at |
|---|---|
| [app/Contracts/PixGateway.php](app/Contracts/PixGateway.php) | The interface the app depends on |
| [app/Services/Gateways/MercadoPagoGateway.php](app/Services/Gateways/MercadoPagoGateway.php) | Idempotency keys, HMAC webhook signature check, a log line per call without tokens |
| [app/Services/OnlinePaymentService.php](app/Services/OnlinePaymentService.php) | `notified()` treats the webhook as a hint, `sync()` asks the gateway, `markPaid()` locks the row; `expireHolds()` and `syncPending()` run from the scheduler |

## Tests

| File | What it proves |
|---|---|
| [tests/TenantTestCase.php](tests/TenantTestCase.php) | Helpers that build tenants and hit them on their own subdomain |
| [tests/Feature/TenantResolutionTest.php](tests/Feature/TenantResolutionTest.php) | Central domain, tenant subdomain, unknown subdomain |
| [tests/Feature/PanelTest.php](tests/Feature/PanelTest.php) | An owner cannot open another tenant's record by id |
| [tests/Feature/BookingTest.php](tests/Feature/BookingTest.php) | Double booking rejected, multi-slot services block consecutive slots |
| [tests/Feature/ClassCapacityTest.php](tests/Feature/ClassCapacityTest.php) | Group classes fill up to capacity, one seat per phone |
| [tests/Feature/BookingReleaseTest.php](tests/Feature/BookingReleaseTest.php) | Schedules that open on a set date, in the tenant's time zone |
| [tests/Feature/OnlinePaymentTest.php](tests/Feature/OnlinePaymentTest.php) | Gateway faked with `Http::fake()`: token never leaves the server, webhook verified against the API |
| [tests/Browser/public.spec.js](tests/Browser/public.spec.js), [support.js](tests/Browser/support.js), [playwright.config.js](playwright.config.js) | Playwright smoke test that opens the real pages |
| [phpunit.xml](phpunit.xml) | SQLite in memory, array cache and sync queue for the suite |

---

**Português.** Arquivos reais do repositório privado, sem edição, nos caminhos originais. Não rodam sozinhos: models, migrations, controllers, telas Vue e configuração continuam privados. As tabelas acima dizem o que olhar em cada um.

<sub>© 2026 Antônio Gabriel. All rights reserved. Published for reading only; no license is granted to reuse this code.</sub>
