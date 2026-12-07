# Architecture

[Português](pt-BR/arquitetura.md) · [Back to the case study](../README.md)

Marcaí is a Laravel 12 monolith with a Vue 3 and Inertia frontend. One application serves every business, and each business reaches it through its own subdomain. The diagrams below show the four flows that carry most of the design.

## Containers

```mermaid
flowchart LR
    U["Browser or phone"] --> C["Caddy<br/>HTTPS per subdomain"]
    C --> N["nginx"]
    N --> A["app<br/>PHP-FPM, Laravel"]
    A --> M[("MySQL 8")]
    A --> V[("Valkey<br/>cache, sessions, queue")]
    Q["queue worker"] --> V
    S["scheduler<br/>runs every minute"] --> A
    R["Reverb<br/>WebSocket server"]
    A --> R
    U -. "WebSocket" .-> R
    A --> G["Mercado Pago"]
    A --> T["Telegram and Web Push"]
```

Everything runs in Docker Compose, in development and in production. The production image does not mount the code: assets and `vendor` are baked in at build time.

## 1. A request and tenant isolation

```mermaid
sequenceDiagram
    participant B as Browser
    participant C as Caddy
    participant L as Laravel
    participant D as MySQL
    B->>C: https://business.example/painel/servicos/12
    C->>L: is business.example an active business?
    L-->>C: 200 only for a registered, active business
    C->>L: forwards the request
    Note over L: ResolveTenant runs first<br/>sets the current tenant from the host
    Note over L: Route model binding runs after<br/>so the tenant global scope already applies
    L->>D: select from services where id = 12 and tenant_id = current
    D-->>L: row or nothing
    L-->>B: Inertia page, or 404 for another business's record
```

- The tenant comes from the host and is kept in a `TenantContext`. It is never read from the request body.
- Every tenant-owned model uses a trait that adds a global scope and fills `tenant_id` on create. Panel code never writes `where tenant_id`.
- `ResolveTenant` is prepended to the web middleware group. If it ran after route model binding, a customer could open another business's record by guessing the id.
- Caddy issues a certificate on demand, but first asks the app whether the domain belongs to an active business. Without that check, anyone pointing a domain at the server could burn the certificate quota.

## 2. Booking a slot

```mermaid
sequenceDiagram
    participant P as Public page
    participant A as AppointmentService
    participant K as Cache lock
    participant G as Availability grid
    P->>A: book(service, day, start time)
    A->>K: acquire lock "tenant 7, booking, 2026-12-05"
    A->>G: check the slots again, inside the lock
    alt slot still free
        A->>A: create the appointment
        A->>G: forget the cached grid for that day
        A-->>P: confirmed
    else slot taken meanwhile
        A-->>P: unavailable, pick another time
    end
    A->>K: release lock
```

- The grid for a day is cached under a versioned key: `tenant:{id}:v{version}:day:{date}`.
- Changing opening hours, services or settings bumps the tenant version, which drops that business's whole cache. Changing one appointment drops only that day.
- An appointment is only ever created through the booking, order or recurrence services, all of which take the lock and re-check availability. Nothing creates one directly.
- A service made of several slots is only offered when all of them fit in the same period, so a combo never crosses the lunch break.

## 3. Paying with Pix

```mermaid
sequenceDiagram
    participant Cu as Customer
    participant M as Marcaí
    participant MP as Mercado Pago
    Cu->>M: books, the business requires payment
    M->>M: appointment created as Pending with a payment deadline
    M->>MP: create order, with an idempotency key
    MP-->>M: Pix code and QR
    M-->>Cu: shows the Pix, polls every 5 seconds
    MP-->>M: notification, only a trigger
    M->>MP: fetch the order with the business's own token
    MP-->>M: paid
    M->>M: lock the payment row, apply it, mark Confirmed
    Note over M: Deadline passed without payment:<br/>check once more, cancel the order at the gateway,<br/>release the slot
```

- The business connects its own Mercado Pago account. The token is stored encrypted, hidden from serialization and redacted from the audit log. The platform never holds the money.
- The webhook is only a trigger. The payment is always fetched from the gateway before it is trusted, and a per-minute command covers the case where the notification never arrives.
- When a held slot is released, the order is also cancelled at the gateway so nobody can pay for a slot that is gone.
- A payment that arrives for an already cancelled appointment is recorded, and the owner is told to refund it in the gateway. The platform never refunds on its own.
- Every call, every notification and every decision is logged on a dedicated channel, never with the token or the Pix code.

## 4. From commit to production

```mermaid
flowchart TD
    A["Commit on main"] --> B["Timer checks every 2 minutes"]
    B --> C{"Inside the nightly window?"}
    C -- "no" --> D["Waits, or someone presses Publish now"]
    D --> E
    C -- "yes" --> E["Build the images"]
    E --> F{"Build ok?"}
    F -- "no" --> G["Nothing goes up, Telegram alert, no retry loop"]
    F -- "yes" --> H["Start the new containers"]
    H --> I["Run migrations"]
    I --> J["Health check against nginx"]
    J --> K["Compare the served asset manifest with the image's"]
    K --> L["Telegram report: what shipped and which migrations ran"]
```

- Deploys happen on a fixed nightly window so containers do not restart while customers are booking.
- A broken build never starts: the build runs before the containers are replaced.
- The health check goes to nginx, not to Caddy, which would block waiting for a certificate that does not exist yet.
- Migrations stay compatible with the previous version of the code. A release adds columns and tables, and never renames or drops them in the same deploy.
- The deploy notice is sent from a script on the host, outside the application, so a failure to boot the app does not silence the alert.

## Frontend

- Vue 3 with the Composition API, Inertia for routing and Tailwind CSS 4.
- Each screen loads on demand. Splitting them cut the public booking page from about 1.2 MB of JavaScript to about 350 KB.
- Brand colors come from the business, and every screen has to fit a 320 px wide phone without sideways scrolling.
