# Event Ticketing: Implementation Plan (approved)

> **Status:** All phases (P0 to P10) implemented and committed on 2026-12-14. 196 tests passing on PostgreSQL (switched from MySQL 8.4 on 2026-12-14). First demo Dec 15, final deadline before Dec 18, 2026.
> **Scope:** quantity-based ticketing. There is **no** individual seat selection, and no BookMyShow-style seat locking.
> **Rule for every phase:** implement, test, run Pint, PHPStan and the tests, smoke-test the API, update the README, commit.

---

## 1. Overview

A backend ticketing platform:

- Organisers create and publish events with limited capacity.
- Attendees browse events and hold a **quantity** of tickets for 10 minutes.
- A simulated payment provider confirms the payment through an HMAC-signed webhook.
- Unpaid holds expire and release their seats.
- Attendees can cancel a paid booking up to 24 hours before the event. An unpaid hold can be released at any time (decided 2026-12-15: the cutoff is a refund policy).
- When an event is sold out, users can join a waitlist. Waitlisted users are notified in FIFO order when seats are released.
- Admins see cached statistics and can generate CSV sales reports.

**Core guarantees:** the system never oversells, never double-charges, and never lets one user see another user's data, even under concurrent load.

**Money:** all amounts are integer **paise** (INR). Column names are `price_paise` and `amount_paise`. Floats are never used.

---

## 2. Technology stack

| Component | Choice |
|---|---|
| Framework | Laravel 13 |
| PHP | 8.5.x (local CLI 8.5.13; Sail uses the latest 8.5 patch) |
| Database | PostgreSQL 18 |
| Cache / Queue | Redis |
| Auth | Laravel Sanctum |
| Docker | Laravel Sail |
| Mail | Mailpit |
| Tests | Pest, against **PostgreSQL** (never SQLite) |
| Quality | Pint (enforces strict types), Larastan level 6+, `composer audit` |
| CI | GitHub Actions |

Phase 0 checks that every dependency works with Laravel 13 and PHP 8.5, and records the resolved versions in the README.

---

## 3. Architecture

Modular monolith. Controllers stay thin, business rules live in services only, and there are no repositories or extra interfaces.

```
app/
  Enums/          Role, EventStatus, BookingStatus, PaymentStatus, ReportStatus
  DTOs/           readonly input DTOs (CreateEventData, UpdateEventData, HoldTicketsData, ...)
  ValueObjects/   Money
  Models/
  Services/       AuthService, EventService, BookingService, PaymentService,
                  WebhookService, WaitlistService, StatsService, IdempotencyService
  Http/
    Controllers/  thin: validate -> DTO -> service -> Resource
    Requests/     Form Requests
    Resources/    API Resources
    Middleware/   EnsureRole, EnsureIdempotency, VerifyWebhookSignature
  Policies/       EventPolicy, BookingPolicy, ReportExportPolicy
  Events/         BookingHeld, BookingConfirmed, BookingCancelled, BookingExpired,
                  PaymentRefundRequested, EventPublished, EventUpdated
  Listeners/      SendBookingConfirmation, NotifyWaitlist, InvalidateStatsCache,
                  BumpEventListingCacheVersion
  Jobs/           FakePaymentProviderJob, RefundPaymentJob, ReleaseExpiredHolds,
                  NotifyWaitlistEntries, GenerateSalesReport
  Mail/           BookingConfirmedMail
  Notifications/  SeatsAvailableNotification
  Console/        demo:stampede, demo:webhook
```

Rules:
- `declare(strict_types=1)` in every PHP file, enforced by Pint.
- Explicit `$fillable` on every model. `role`, `status`, `available_seats` and `organiser_id` are never fillable; only services set them.
- Dependency injection everywhere.
- Domain events implement `ShouldDispatchAfterCommit`, and the queue config sets `after_commit => true`.

---

## 4. Database schema

### Relationships
```
users 1─* events (organiser_id)
users 1─* bookings *─1 events
bookings 1─* payments         (one row per payment attempt)
payments 1─* processed_webhooks
users 1─* waitlist_entries *─1 events
users 1─* report_exports *─1 events
users 1─* idempotency_records
```

### Tables

| Table | Columns |
|---|---|
| **users** | id, name, email (unique), password, role, timestamps |
| **events** | id, organiser_id, title, venue, starts_at, total_seats, available_seats, price_paise, currency (default `INR`), status, poster_path (nullable), published_at (nullable), timestamps |
| **bookings** | id, user_id, event_id, quantity, status, amount_paise, currency, hold_expires_at, idempotency_key, confirmed_at, cancelled_at, expired_at, timestamps |
| **payments** | id, booking_id, attempt_no, idempotency_key, provider_transaction_id (nullable), amount_paise, currency, status, paid_at, failed_at, refunded_at, timestamps, plus two partial unique indexes (see constraints) |
| **processed_webhooks** | id, provider_event_id, payment_id (nullable), outcome, processed_at, timestamps |
| **waitlist_entries** | id, event_id, user_id, notified_at (nullable), timestamps |
| **report_exports** | id, admin_id, event_id, status, path (nullable), error (nullable), completed_at, timestamps |
| **idempotency_records** | id, user_id, scope, key, request_hash, status (`processing`/`completed`), owner_token, locked_until, response_status, response_body, expires_at, timestamps |
| **fake_provider_charges** | id, idempotency_key, transaction_id, amount_paise, currency, outcome, timestamps (simulation only: the provider's own idempotency store) |

### Constraints and indexes

| Table | Constraint / index | Purpose |
|---|---|---|
| events | `CHECK (available_seats >= 0 AND available_seats <= total_seats)`, unsigned ints | Inventory can never go negative, even if the code has a bug |
| events | index `(status, starts_at)`, FK `organiser_id` | Public listing |
| bookings | `unique(user_id, idempotency_key)` | Final guard against duplicate bookings |
| bookings | index `(status, hold_expires_at)` | Expiry sweep |
| bookings | index `(event_id, status)` | Stats, reports, occupancy |
| payments | `unique(idempotency_key)` | A provider retry never creates a second charge |
| payments | `unique(provider_transaction_id)` | No duplicate provider transactions |
| payments | `unique(booking_id, attempt_no)` | Ordered attempts |
| payments | partial unique index `(booking_id) WHERE status = 'succeeded'` | At most **one successful payment per booking** |
| payments | partial unique index `(booking_id) WHERE status = 'pending'` | At most **one in-flight attempt per booking** |
| processed_webhooks | `unique(provider_event_id)` | Duplicate-delivery guard |
| waitlist_entries | `unique(event_id, user_id)`, index `(event_id, notified_at, id)` | No duplicate entries, FIFO lookup |
| idempotency_records | `unique(user_id, scope, key)`, index `expires_at` | Database-level request deduplication |
| fake_provider_charges | `unique(idempotency_key)` | Provider-side idempotency |

**Inventory invariant** (checked in tests and by `demo:stampede`):
`available_seats + SUM(quantity of bookings in held or confirmed) = total_seats`

### Money
- Integers (paise) everywhere: DB columns, DTOs, services, resources, tests.
- `Money` value object: a `final class` with `public readonly int $paise`, `public readonly string $currency`, and a virtual property hook `public string $formatted { get => ... }`, which renders for example `₹1,499.00`. It isn't a `readonly class`, because hooked properties can't be readonly.
- A booking stores `amount_paise = price_paise × quantity` when the hold is created. Later price changes don't affect existing bookings.

---

## 5. Enums

| Enum | Cases | Behaviour |
|---|---|---|
| `Role` | admin, organiser, attendee | Eloquent cast on users |
| `EventStatus` | draft, published | |
| `BookingStatus` | held, confirmed, cancelled, expired | `canTransitionTo()`, `occupiesSeats()` (held or confirmed) |
| `PaymentStatus` | pending, succeeded, failed, refund_pending, refunded | `canTransitionTo()`, `isTerminal()` |
| `ReportStatus` | pending, ready, failed | |

Allowed transitions (anything else throws `InvalidStateTransition`):
- Booking: `held → confirmed | cancelled | expired`, `confirmed → cancelled`
- Payment: `pending → succeeded | failed`, `succeeded → refund_pending`, `pending → refund_pending` (late success), `failed → refund_pending` (delayed success on a stale attempt), `refund_pending → refunded`

---

## 6. API endpoints

| Method | Path | Access |
|---|---|---|
| POST | `/api/v1/register` | Guest. **Always creates an attendee.** |
| POST | `/api/v1/login` | Guest, throttled (5/min per email and IP) |
| POST | `/api/v1/logout` | Authenticated: revokes the current token |
| GET | `/api/v1/me` | Authenticated |
| GET | `/api/v1/tokens` | Authenticated: own tokens |
| DELETE | `/api/v1/tokens/{id}` | Authenticated: own tokens only (`$user->tokens()`) |
| GET | `/api/v1/events` | Public, cached, throttled (60/min per IP) |
| GET | `/api/v1/events/{event}` | Public if published; the owning organiser can see drafts |
| GET | `/api/v1/posters/{event}` | `signed` middleware (temporary signed URL) |
| GET | `/api/v1/organiser/events` | Organiser: own events |
| POST | `/api/v1/events` | Organiser |
| PATCH | `/api/v1/events/{event}` | Organiser and `EventPolicy::update` |
| POST | `/api/v1/events/{event}/publish` | Organiser and `EventPolicy::update` |
| POST | `/api/v1/events/{event}/poster` | Organiser and `EventPolicy::update` |
| POST | `/api/v1/bookings` | Attendee, **`Idempotency-Key` required**, throttled (10/min per user) |
| GET | `/api/v1/bookings` | Attendee: own bookings only |
| GET | `/api/v1/bookings/{booking}` | Owner only (**404** for anyone else) |
| POST | `/api/v1/bookings/{booking}/pay` | Owner, returns 202 |
| POST | `/api/v1/bookings/{booking}/cancel` | Owner and `BookingPolicy::cancel` |
| POST | `/api/v1/events/{event}/waitlist` | Attendee, only while the event is sold out |
| DELETE | `/api/v1/events/{event}/waitlist` | Attendee: leave the waitlist |
| POST | `/api/v1/webhooks/payments` | HMAC only (no Sanctum) |
| GET | `/api/v1/admin/stats` | Admin |
| POST | `/api/v1/admin/events/{event}/reports` | Admin |
| GET | `/api/v1/admin/reports/{report}` | Admin who created it |
| GET | `/api/v1/admin/reports/{report}/download` | Admin who created it, only when `ready` |

**Errors:** `{"error": {"code": "...", "message": "..."}}`

| Code | HTTP |
|---|---|
| `IDEMPOTENCY_KEY_MISSING` | 400 |
| `SOLD_OUT`, `IDEMPOTENCY_KEY_REUSED`, `REQUEST_IN_PROGRESS` (plus `Retry-After`), `INVALID_STATE` | 409 |
| `HOLD_EXPIRED`, `CANCELLATION_WINDOW_CLOSED`, `CAPACITY_BELOW_OCCUPIED`, validation | 422 |
| Resource not owned | 404 |
| Bad webhook signature | 401 |

---

## 7. Transaction and locking strategy

**Lock order is always Event → Booking → Payment.**
An operation that only knows a booking or payment ID first reads it *without* a lock to find `event_id`, then locks in that order, then **re-reads its rows under the lock** before deciding anything. The event row is where all inventory changes for an event are serialized.

| Operation | Inside one `DB::transaction` |
|---|---|
| **Hold** | Lock the event. Check it's published and `starts_at > now`. Lazily expire this event's stale holds. Check `available_seats >= qty`. Decrement. Create a `held` booking with `amount_paise` and `hold_expires_at = now + 10 min`. |
| **Capacity update** | Lock the event. `occupied = total_seats − available_seats`. Reject if `new_total < occupied`, otherwise `available_seats = new_total − occupied`. |
| **Pay** | Lock the event, booking and the latest payment. Booking must be `held` and the hold not expired (otherwise lazily expire it and return `HOLD_EXPIRED`). Reuse the pending attempt, or create attempt `n+1` if the last one failed. Dispatch the provider job after commit. |
| **Webhook** | Insert into `processed_webhooks` (a duplicate means no-op and 200). Lock the event, booking and payment attempt, then apply the rules in §8. |
| **Expire** (job or lazy) | Lock the event and booking. Re-check `held` and `hold_expires_at <= now`. Mark `expired` and restore seats. |
| **Cancel** | Lock the event and booking. Status must be `held` or `confirmed`; for `confirmed`, the 24h rule must pass. Mark `cancelled`, restore seats, and mark a succeeded payment `refund_pending`. |

- **Seats are restored exactly once:** only during a held/confirmed → terminal transition, re-checked under the lock. A second attempt sees the terminal status and does nothing.
- **Single definition of "expired":** `Booking::isHoldExpired()` means `hold_expires_at <= now()`.
- **Two expiry mechanisms:** lazy expiry in hold, pay and webhook processing keeps availability correct even if the scheduler is down. `ReleaseExpiredHolds` is the recovery sweep.
- **Cancellation boundary (paid bookings):** allowed if `now <= starts_at − 24h`. Exactly 24h before is allowed; 1 second later is rejected.
- **Side effects run after commit:** events, jobs, mail and cache invalidation never fire for a transaction that rolled back.

---

## 8. Payment strategy

### Attempts
- `payments` has **one row per attempt**. A booking can have several attempts, but:
  - at most one `pending` attempt (partial unique index)
  - at most one `succeeded` attempt (partial unique index)
- Calling `/pay` again while an attempt is pending returns that same attempt, with the same `idempotency_key`. There's no new charge.
- A new attempt (`attempt_no + 1`, new key) is allowed only once the previous attempt is `failed`.

### Simulated provider
1. `FakePaymentProviderJob` (tries 5, backoff [5, 15, 30]s) charges through `fake_provider_charges` using the attempt's `idempotency_key`. A retried job gets back **the same** `transaction_id`, so there's no second charge.
2. The job stores `provider_transaction_id` on the attempt row.
3. It POSTs a webhook containing `provider_event_id`, `transaction_id`, `reference` (the attempt's idempotency key), `amount_paise`, `currency` and `status`.
4. In non-production environments, an `outcome` option simulates `success`, `fail`, `delay` or `wrong_amount` for demos and tests.

### Webhook verification (`VerifyWebhookSignature` middleware)
- Read the **raw** request body.
- Parse the header `X-Signature: t=<unix>,v1=<hex>`.
- Compute `hash_hmac('sha256', "{$t}.{$rawBody}", $secret)` and compare it with `hash_equals`.
- Reject a timestamp outside ±300s.
- Any failure returns 401. The signature and body are never logged.

### Webhook processing (`WebhookService`, one transaction)
1. Insert `processed_webhooks(provider_event_id)`. A unique violation means the event was already processed: return 200 and do nothing.
2. Resolve the attempt by `provider_transaction_id`. Its `reference` must equal the attempt's `idempotency_key`. **An attempt is always identified by its own transaction ID, never by "the booking's latest payment".**
3. Lock the event, booking and **that attempt**.
4. Validate that `amount_paise` and `currency` match the attempt exactly. A mismatch is rejected and recorded with outcome `amount_mismatch`.
5. Apply the transition, based on the attempt's own state:

| Webhook | Attempt state | Booking state | Result |
|---|---|---|---|
| success | pending | held, not expired | attempt → `succeeded`, booking → `confirmed`, `BookingConfirmed` |
| success | pending | expired, cancelled, or hold lapsed (lazily expired first) | attempt → `refund_pending`, `RefundPaymentJob`. The booking is **not** confirmed, and released seats are never re-allocated to it. |
| success | **failed** (stale, earlier attempt) | any | attempt → `refund_pending`, `RefundPaymentJob`. **The booking and newer attempts are not touched.** |
| failed | pending | any | attempt → `failed`. The booking stays `held`, and the user may retry. |
| any | terminal (`succeeded`/`refunded`/`refund_pending`) | any | No-op: out-of-order or duplicate. Recorded as `ignored`. |

**A delayed webhook from an earlier failed attempt can only ever modify its own attempt row.** It never confirms the booking, never changes a newer pending attempt, and a stray success is refunded.

- **Payment vs expiry race:** both take the event lock first, so they run one after the other. Whichever runs second sees the final state.
- **Refunds:** `RefundPaymentJob` simulates the provider refund and moves `refund_pending → refunded`.

---

## 9. Idempotency strategy (booking creation)

**Scope:** `user_id` + route name. **Hash:** `sha256` of the canonical JSON body, built with the pipe operator.

**Ownership and takeover are decided by the database. Redis is only an optimisation.**

### Lifecycle (`EnsureIdempotency` middleware + `IdempotencyService`)
1. **Header check:** missing returns 400 `IDEMPOTENCY_KEY_MISSING`.
2. **Optional fast path:** `Cache::lock("idem:{user}:{scope}:{key}", 30)`, non-blocking. If it's held, return 409 `REQUEST_IN_PROGRESS` early. Correctness doesn't depend on this step.
3. **Claim with a database insert:**
   `INSERT idempotency_records (..., status='processing', owner_token=<uuid>, locked_until=now+30s)`
   Success means this request owns the key.
4. **If the insert hits the unique constraint**, read the existing record:
   - `completed` with the **same hash**: replay the stored status and body, adding `Idempotent-Replayed: true`.
   - `completed` with a **different hash**: 409 `IDEMPOTENCY_KEY_REUSED`.
   - `processing` with a different hash: 409 `IDEMPOTENCY_KEY_REUSED`.
   - `processing` and `locked_until > now`: 409 `REQUEST_IN_PROGRESS`.
   - `processing` and `locked_until <= now` (the previous owner crashed): **atomic takeover with a compare-and-set:**
     ```sql
     UPDATE idempotency_records
        SET owner_token = :new_token, locked_until = :now_plus_30
      WHERE id = :id AND status = 'processing'
        AND locked_until <= :now AND owner_token = :seen_token
     ```
     If one row is affected, this request is the new owner. If zero rows are affected, another request won the takeover: return 409 `REQUEST_IN_PROGRESS`.
5. **Run the controller.**
6. **Completion, conditional on ownership:**
   ```sql
   UPDATE idempotency_records SET status='completed', response_status=?, response_body=?
    WHERE id = ? AND owner_token = :my_token
   ```
   If zero rows are affected, this request lost ownership (its lease expired and it was taken over), so it doesn't overwrite the record.
   - 2xx and deterministic 4xx (for example `SOLD_OUT`) are stored as `completed`.
   - 5xx: the record is deleted (`WHERE owner_token = :my_token`) so the client can retry.
7. **Final safeguard:** `BookingService::hold` looks up any existing booking for `(user_id, idempotency_key)` and returns it, and also catches the `unique(user_id, idempotency_key)` violation. Even if a takeover re-runs the request after a crash that happened post-commit, **only one booking can exist**.
8. A scheduled command prunes records past `expires_at` (24h).

---

## 10. Waitlist

- `POST /api/v1/events/{event}/waitlist` is allowed only for a published, upcoming event with `available_seats = 0`. Duplicate joins are blocked by `unique(event_id, user_id)` and return 409.
- **Notifications do not reserve seats.** A notified user books through the normal hold flow and competes for the released seats like everyone else.
- On `BookingCancelled` or `BookingExpired`, the `NotifyWaitlist` listener dispatches `NotifyWaitlistEntries(eventId, releasedQuantity, sourceBookingId)`:
  - `ShouldBeUnique`, with `uniqueId = "{event}:{sourceBooking}"`. One release produces exactly one job, even if the listener runs twice.
  - `tries = 3`, `backoff = [10, 30, 60]`, and `failed()` logs the IDs.
- The job runs one transaction:
  1. `SELECT ... WHERE event_id = ? AND notified_at IS NULL ORDER BY id LIMIT :releasedQuantity FOR UPDATE` (FIFO).
  2. Set `notified_at = now()` on exactly those rows.
  3. After commit, send `SeatsAvailableNotification` (queued) to each.
- Each entry is marked under the lock **before** sending, so no one is notified twice.
- Future enhancement, not built now: a temporary seat offer or reservation for notified users.

---

## 11. Public event listing

`GET /api/v1/events`: published and upcoming events only, paginated. Filters: `from`, `to`, `venue`, `max_price_paise`, `q`.

- **Static page data is cached:** key = `events:list:v{version}:{sha1(normalised query params)}`, TTL 5 min. The version is bumped by `EventPublished` and `EventUpdated`. Organisers are eager-loaded with `with('organiser:id,name')`.
- **Availability is read live in a single query per page:**
  `Event::whereIn('id', $pageIds)->pluck('available_seats', 'id')` runs as **one query for all events on the page**, then the values are merged into the resources. There's no per-event lookup (no N+1), and availability is never stale because of the cache.
- Holds, expiries and cancellations therefore don't need to invalidate the listing cache. Inventory changes are always visible immediately.
- Signed poster URLs are generated **when the response is built**, never cached, so they can't be served after they've expired.
- `Model::preventLazyLoading()` in development and tests catches any N+1 query that slips in.
- Rate limiter `public`: 60/min per IP.

---

## 12. Admin statistics and reports

### `GET /api/v1/admin/stats`
| Metric | Definition |
|---|---|
| `tickets_sold` | `SUM(bookings.quantity) WHERE status = 'confirmed'` |
| `revenue_paise` | `SUM(payments.amount_paise) WHERE status = 'succeeded'`. Refunded and `refund_pending` payments are **excluded**. Cancelling a confirmed booking moves its payment to `refund_pending`, which removes it from revenue. The one-success-per-booking index ensures each booking counts at most once. |
| `refunded_paise` (informational) | `SUM(amount_paise) WHERE status IN ('refund_pending','refunded')` |
| per event | The same metrics, grouped by `event_id` |

- Cached in Redis (`stats:global`, `stats:event:{id}`). Recomputation uses `Cache::lock` so only one request rebuilds a missing entry at a time.
- The `InvalidateStatsCache` listener runs on `BookingConfirmed`, `BookingCancelled` and `PaymentRefundRequested`, and clears the global key and the event's key after commit.

### CSV reports
- `POST /api/v1/admin/events/{event}/reports` creates a `report_exports` row (`pending`) and dispatches `GenerateSalesReport`.
- The job (`tries = 3`, backoff) streams rows with `chunkById(500)` and eager loading into a private-disk CSV. It sets `ready`, `path` and `completed_at`. `failed()` sets `failed` and `error`.
- Download is allowed only for the **admin who created the report** (`ReportExportPolicy`) and only when it's `ready`. The file is streamed, so the path is never exposed.

---

## 13. Security checklist
- [x] Sanctum auth, token listing and revocation scoped to `$user->tokens()`
- [x] Registration always creates an **attendee**. `role` is never fillable. Organiser and admin accounts come **only from the seeder**.
- [x] `EnsureRole` middleware for broad access, Policies for ownership (Event, Booking, ReportExport)
- [x] IDOR: bookings always loaded via `$user->bookings()`; non-owners get 404
- [x] Rate limiters: `login`, `bookings`, `public`
- [x] Explicit `$fillable` and `preventSilentlyDiscardingAttributes`
- [x] Uploads: `File::image()->types(['jpg','png','webp'])->max(2048)` (finfo checks the real content), private disk, random filenames, streamed through a `signed` route
- [x] Webhook: raw-body HMAC, `hash_equals`, timestamp tolerance, `processed_webhooks` replay guard
- [x] Logs carry **IDs only**: never tokens, passwords, signatures, secrets or payment payloads. Request-ID context is added via `Log::shareContext`.
- [x] Startup checks: the app fails to boot outside tests without `PAYMENT_WEBHOOK_SECRET`, `APP_KEY` and the DB and Redis settings
- [x] Consistent JSON error rendering in `bootstrap/app.php`
- [x] Failed jobs: the `failed_jobs` table, `failed()` hooks, retries demonstrated

---

## 14. Modern PHP (where it genuinely helps)

| Feature | Where |
|---|---|
| Backed enums with methods and `match` | `BookingStatus::canTransitionTo()`, `PaymentStatus::canTransitionTo()` |
| Readonly DTO classes and constructor promotion | `CreateEventData`, `HoldTicketsData`, `WebhookPayload` |
| Property hooks | `Money::$formatted` (virtual get hook) |
| Pipe operator `\|>` (8.5) | Idempotency request hash: `$body \|> self::canonicalize(...) \|> json_encode(...) \|> (fn ($j) => hash('sha256', $j))` |
| First-class callables | Pipelines above, CSV row mapping |
| Strict types | Every file, enforced by Pint |

---

## 15. Seeded demo data

| Role | Email | Password |
|---|---|---|
| Admin | `admin@event-ticketing.test` | `password` |
| Organiser | `organiser1@event-ticketing.test` | `password` |
| Organiser | `organiser2@event-ticketing.test` | `password` |
| Attendees ×20 | `attendee1..20@event-ticketing.test` | `password` |

These are demo-only credentials, documented in the README. The seeder is idempotent: it skips creation if the admin already exists.

Events:
- Published upcoming events across both organisers
- Drafts
- A past event
- An event starting within 24h (for the cancellation rule)
- **An event with exactly 5 seats** for the stampede demo

---

## 16. Phases

Priorities: 🔴 critical for the Dec 15 demo · 🟠 right after the core flow · 🟢 can follow the first demo.
No assignment requirement is dropped; this ordering only schedules the work.

### P0: Setup and tooling 🔴 (~1.5h, no dependencies)
- [x] Laravel 13 app, Sail with PHP 8.5 runtime, PostgreSQL 18, Redis, Mailpit
- [x] Confirm the versions of every dependency and record them in the README
- [x] `php artisan install:api` (Sanctum)
- [x] Redis for cache and queue (`after_commit => true`), PostgreSQL `testing` database
- [x] `.env.example` and startup checks for required env variables
- [x] `pint.json` (Laravel preset plus `declare_strict_types`)
- [x] Larastan `phpstan.neon` (level 6+)
- [x] `AppServiceProvider`: `preventLazyLoading`, `preventSilentlyDiscardingAttributes`, `preventAccessingMissingAttributes` (non-production)
- [x] Basic CI: Pint `--test`, PHPStan, `composer audit`, Pest against PostgreSQL and Redis services
- [x] `make setup`: sail up, composer install, key generation if missing, `migrate` (**not** fresh), idempotent seed, then print the commands for the queue worker and scheduler. `make reset` is the explicitly destructive rebuild.

### P1: Domain and database 🔴 (~2h, depends on P0)
- [x] Enums (§5) with transition tests
- [x] Migrations with every constraint and index (§4), including the CHECK and the generated guard columns
- [x] Models: casts, relationships, explicit `$fillable`, `$hidden`
- [x] `Money` value object
- [x] Factories for all models
- [x] Seeders (§15)
- [x] Tests: enum transitions, CHECK constraint rejects negative inventory, payment guard columns reject a second success or a second pending attempt

### P2: Auth and roles 🔴 (~1h, depends on P1)
- [x] Register (always attendee), login (throttled), logout, `me`, list and revoke tokens
- [x] `EnsureRole` middleware, JSON error rendering
- [x] Tests: register; `role: admin` is ignored; login OK and failed; revoke own token; cannot revoke another user's token

### P3: Event management 🔴 (~1.5h, depends on P2)
- [x] Form Requests, readonly DTOs, `EventService`, `EventResource`, `EventPolicy`
- [x] Create, update, publish (publish validates that the event is complete and upcoming), organiser's own events
- [x] Capacity update under the event lock (§7)
- [x] Basic poster upload and signed route (hardening comes in P9)
- [x] Tests: organiser creates; attendee can't; can't update another organiser's event; can't publish an invalid event; can't reduce capacity below occupied seats; price change leaves existing `amount_paise` alone

### P4a: Hold and idempotency 🔴 (~2.5h, depends on P3)
- [x] `BookingService::hold` with lock, lazy expiry and checks (§7); quantity 1–10; attendees only
- [x] `EnsureIdempotency` and `IdempotencyService` with database claim, CAS takeover and owner-conditional completion (§9)
- [x] `BookingResource`, booking list and show (owner only)
- [x] Tests: hold OK; sold out; invalid quantity; unpublished or past event; same key replays; same key with different payload gets 409; stale-processing takeover; lost ownership doesn't overwrite; another user's booking gets 404

### P4b: Payments and webhook 🔴 (~2.5h, depends on P4a)
- [x] `payments` attempts, `/pay`, `FakePaymentProviderJob` with `fake_provider_charges`
- [x] `VerifyWebhookSignature` and `WebhookService` (§8)
- [x] `BookingConfirmed`, then the queued `BookingConfirmedMail`
- [x] `RefundPaymentJob`
- [x] `demo:webhook {payment} --replay|--tamper|--wrong-amount|--stale-attempt`
- [x] Tests: valid webhook; invalid HMAC; old timestamp; duplicate webhook; duplicate `/pay` reuses the attempt; provider retry doesn't charge twice; wrong amount; late success becomes `refund_pending`; delayed success on a failed attempt doesn't touch the newer attempt or the booking; no duplicate confirmation

### P4c: Expiry and cancellation 🔴 (~1.5h, depends on P4a)
- [x] `ReleaseExpiredHolds` (`ShouldBeUnique`, tries, backoff, `chunkById(100)`, a transaction per booking), scheduled `everyMinute()->withoutOverlapping()`
- [x] Cancel endpoint and `BookingPolicy::cancel`, refund for a confirmed booking
- [x] Prune command for idempotency records, scheduled daily
- [x] Tests: expiry restores seats once; lazy expiry frees seats with no scheduler; cancel; duplicate cancel; 24h boundary (exactly 24h passes, 24h − 1s fails); pay vs expire race; inventory invariant holds after every flow

### P4d: Concurrency proof 🔴 (~1.5h, depends on P4a, re-run after P4b and P4c)
- [x] `php artisan demo:stampede {event} --concurrency=50`: **separate processes** (`Concurrency` facade, process driver), one attendee per process, a shared start-time barrier; prints a success/failure table, remaining seats and the invariant check
- [x] Pest `->group('concurrency')` using `DatabaseTruncation` (**not** `RefreshDatabase`, whose uncommitted transaction other processes can't see):
  - [x] 5 seats, 50 processes: exactly 5 succeed, 45 get `SOLD_OUT`, `available_seats = 0`, the invariant holds
  - [x] N processes with the same `Idempotency-Key`: exactly one booking
  - [x] Concurrent `/pay` and expiry: a consistent final state

### P5: Waitlist 🟠 (~1h, depends on P4c)
- [x] Join and leave, `NotifyWaitlistEntries` job, `SeatsAvailableNotification` (§10)
- [x] Tests: can join only when sold out; duplicate join gets 409; FIFO order; released quantity N notifies N entries; a re-dispatched job doesn't notify anyone twice; a notification doesn't reserve a seat

### P6: Public listing 🟠 (~1.5h, depends on P3 and P4a)
- [x] Filters, pagination, cache key and version, single-query availability merge, rate limiter (§11)
- [x] Tests: only published and upcoming events; filters; availability is fresh after a hold despite the cache; query count stays constant regardless of page size; 429 when throttled

### P7: Stats and email 🟠 (~1h, depends on P4b)
- [x] `StatsService`, the endpoint, Redis cache with `Cache::lock` rebuild, `InvalidateStatsCache` listener (§12)
- [x] Confirmation email verified in Mailpit
- [x] Tests: definitions (confirmed only; refunded excluded; cancelled confirmed booking excluded); cache invalidated after confirm and cancel

### P8: CSV reports 🟢 (~1.5h, depends on P4b)
- [x] Endpoint, `GenerateSalesReport` (`chunkById(500)`), private storage, status, download policy
- [x] Tests: admin only; only the creator can download; only when ready; a failure sets `failed`

### P9: Hardening 🟢 (~1.5h, depends on P3)
- [x] Poster: content-based validation, size limits, signature and expiry verification tests
- [x] Logging audit (no sensitive data), failed-job demo (`queue:failed`, `queue:retry`)
- [x] Security test sweep (§13)

### P10: CI and docs 🟢 (~1h, depends on all)
- [x] Full CI pipeline (including the concurrency group against PostgreSQL) and Composer caching. Status badge waits for a remote repository (CI is local-only for now)
- [x] README: setup, architecture, locking, idempotency and payment write-ups, demo credentials, `.http` collection

---

## 17. Testing strategy
- Pest, **PostgreSQL in Sail and in CI**. No SQLite anywhere.
- Regular feature tests use `RefreshDatabase`. Concurrency tests use `DatabaseTruncation` and real processes.
- Time-sensitive rules use `Carbon::setTestNow` / `$this->travelTo()`.
- Jobs: `Queue::fake()` for dispatch assertions, plus direct `handle()` tests for job logic.
- The inventory invariant is asserted after every booking-flow test.
- Tests are written **alongside each phase**, never postponed.

---

## 18. Demo script (~10 min)
1. `make setup` and the green CI run
2. Auth: register (role injection ignored), log in, list and revoke tokens. Log in as the seeded organiser and admin.
3. Organiser: create and publish; editing another organiser's event gives 403; reducing capacity below occupied seats gives 422
4. **`demo:stampede` with 5 seats and 50 processes**: exactly 5 bookings, invariant holds
5. Idempotency: replayed response; different payload gives 409
6. Payment: pay, show the worker and the Mailpit email; `demo:webhook` replay is a no-op, a tampered signature gets 401, a wrong amount is rejected, a stale attempt is refunded and the booking is untouched
7. Expiry and late payment become `refund_pending`
8. Cancel: the 24h rule, the seat returned, the waitlist notified in FIFO order
9. Admin stats (cache, then invalidation) and the CSV report
10. Failed job, then `queue:retry`
11. Code walk-through: enums and `match`, readonly DTOs, the `Money` property hook, the pipe operator, the lock-order comment in `BookingService`

---

## 19. Timeline

| When | Work | Est. |
|---|---|---|
| Dec 14 | P0 → P4a | ~8.5h |
| Dec 15 (morning) | P4b, P4c, P4d | ~5.5h |
| **Dec 15** | **First demo**: core flow (§18 items 1–7, 11) | |
| Dec 16 | P5, P6, P7 | ~3.5h |
| Dec 17 | P8, P9, P10, final review | ~4h |

**Fallback if Dec 15 slips:** `RefundPaymentJob` waits (payments stay in `refund_pending`, which is still correct and visible), and the multi-process Pest group moves to Dec 16 while `demo:stampede` is still shown live.

---

## 20. Out of scope
- Individual seat selection or seat maps (BookMyShow-style)
- Seat reservation or offers for waitlisted users (notifications only)
- Real payment provider integration
- Frontend
