# Technical decisions

[Português](pt-BR/decisoes.md) · [Back to the case study](../README.md)

Most of these rules exist because something went wrong once. Each item says what the rule is and the reason, and where it came from a real incident I say so.

## Multi-tenancy

**1. The tenant is resolved before anything else.** The tenant middleware is prepended to the web group, never appended. Route model binding is part of that group, so if the tenant were resolved after it, binding would run without the tenant scope and a customer could open another business's record from the URL. It has happened before. A test now locks it: an owner cannot edit a service that belongs to another business.

**2. The tenant never comes from the request.** It comes from the host, held in a context object, and every tenant-owned model applies a global scope automatically. Panel code does not repeat `where tenant_id`, because the repeated filter hides scoping bugs instead of preventing them.

**3. Cookies are per host.** The session domain is left empty, so each business's panel has its own session. With a shared parent domain, the administrator's cookie was sent to every customer subdomain on every request.

## Scheduling

**4. Booking is serialized and re-checked.** Creating an appointment takes a lock per business and day and confirms the slot again inside the lock. All creation paths go through the same services. That is what prevents two customers from getting the same time.

**5. The cache has a contract.** The grid of a day is cached under a versioned key. Anything that changes hours, services or settings must bump the version, and anything that changes one appointment must forget that one day. The rule is written down because a missed invalidation means the public page offers a time that is already gone, for up to five minutes.

**6. Services that span slots stay in one period.** A 60-minute service made of two slots is offered only if both fall inside the same opening period. Otherwise a combo could cross the lunch break.

**7. Each location keeps its own calendar.** The availability grid returns two occupancy maps, one global and one per location. Merging them into one either made locations block each other or made a business without locations stop seeing conflicts.

## Time

**8. One time zone for storage, the viewer's for display.** The server used to switch its time zone per business, so records written by different parts of the system ended up out of order. Now everything is stored in the application's zone. "Today" for a business is always computed explicitly in the business's zone, and dates shown to a person are converted to the zone of the person looking.

**9. Ranges against datetime columns convert to the app zone, not UTC.** Using UTC shifted the day window by three hours, so a monthly fee paid just after midnight landed on the wrong day of the revenue report. The nightly build caught it, because it runs right at midnight in the capital's zone. A test now covers that exact case.

## Payments

**10. The platform never holds the money.** Each business connects its own Mercado Pago account. The token is encrypted at rest, kept out of mass assignment and serialization, and redacted from the audit log. The customer pays the normal price and the gateway fee comes out of the business's own account, which the screen shows.

**11. A webhook is a hint, not a fact.** The notification only triggers a lookup. The payment status is always fetched from the gateway with the business's own token, and a per-minute command checks open Pix payments in case the notification never comes.

**12. Idempotent calls, and cleanup on the gateway too.** Orders are created with an idempotency key. When a held slot is released or an appointment is cancelled, the order is cancelled at the gateway as well, so no one pays for something that no longer exists.

**13. No automatic refunds.** If a payment arrives for an appointment that was already cancelled, it is recorded and the owner is told to refund it in the gateway.

**14. Every integration logs every call, notification and decision.** Method, path, status, time and ids, on a dedicated channel kept for 90 days. Never the token, never the Pix code, never personal data. A missing log once cost a full round of guessing over a payment reference that only accepted letters, digits and dashes.

## Security and privacy

**15. Login throttling is per login and IP.** Five wrong passwords block that pair, even with the right password afterwards, and the lock doubles up to an hour. It is per pair on purpose: someone guessing an owner's password from elsewhere does not lock the owner out.

**16. Rate limits are named and scoped to the business.** Mobile carriers put many people behind one IP, so a shared numeric limit made unrelated customers block each other. A test fails if any route goes back to an unnamed numeric throttle. Booking forms also have a hidden trap field for bots.

**17. No SVG uploads for logos.** A logo is served from the same domain as the panel, so an SVG with a script would be cross-site scripting between visitor and owner.

**18. Real-time channels check two things.** A private channel is authorized only if the tenant of the request matches the channel and the user belongs to that tenant. Checking only the user would let someone listen to another business's channel by changing the host.

**19. Presence without leaking names.** The "who is online" screen for the administrator does not use a presence channel, because every member of one receives the list of the others. It uses a private channel that carries only counts, and the names come over normal HTTP with a login.

**20. Personal data stays out of logs.** Logins are masked in the access log, error reports and the audit trail carry no personal data, the landing funnel stores totals only, and access records are kept for six months and then deleted. The public page never looks a customer up by phone.

## Delivery

**21. The suite alone is not enough, so there is a browser smoke test.** Three defects reached production with a green PHPUnit suite: a menu deleted from the panel layout, a screen turned black by a `null` prop, and a login 419 caused by a duplicated cookie. In all three the route answered 200. A Playwright smoke test now opens the real pages.

**22. The production image does not mount the code.** PHP never rereads the disk, so every deploy is a build followed by a restart, never a bare `git pull`.

**23. A named volume can freeze the frontend silently.** Docker copies the image's public files into the volume only when it is empty, so after the first deploy new assets never reached nginx and nothing failed. The image now carries the assets in a separate folder, the entrypoint syncs them at start, and the deploy compares the served manifest with the image's before calling the release good.

**24. A single-file mount follows the old file.** When git replaced a config file, the container kept reading the previous version. The deploy now compares the file on disk with the one inside the container and recreates it when they differ.

**25. The PHP patch version is pinned.** The deploy does not pull images, so a loose tag left the server on a version that was missing a security release. The exact version is in both Dockerfiles, and a security fix means changing that number and shipping.

**26. Deploys run on a nightly window.** A commit on the main branch goes live between 23:00 and 23:59 (Amazon time), so containers do not restart while customers are booking. Outside the window there is a "publish now" button for urgent fixes. A commit that failed is not retried until a new one arrives, to avoid a rebuild loop.

**27. The deploy alert does not depend on the app.** It is sent from a script on the host, with its credentials in a file that exists only on the server. If the app fails to boot, the alert still goes out.

## How I work

I build with Claude Code under my direction and review, and the rules above are written down in the repository so that every change, mine or the assistant's, starts from the same constraints. Anything that touches tenant scope, availability or authentication needs a test, and screens have to fit a 320 px phone before they ship.
