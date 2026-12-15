# Event Ticketing

A backend for a ticketing platform. Organisers publish events with limited seats. Attendees hold, pay for and cancel tickets. The system **never oversells, never double-charges, and never lets one user see another user's data**, even when many people book at the same time.

Booking is **quantity-based**: a request for 2 tickets reserves 2 seats from the event's inventory. There is no seat selection.

- **Design and phase plan:** [PLAN.md](PLAN.md)
- **API docs (OpenAPI / Swagger):** http://localhost:8080/docs/api, generated from the code by [Scramble](https://scramble.dedoc.co) (local environment only). Raw spec: `/docs/api.json`.
- **Try the API:** [api.http](api.http) (VS Code REST Client / JetBrains HTTP client)

## Stack

| Component | Version |
|---|---|
| PHP | 8.5.13 (Sail runtime `8.5`) |
| Laravel | 13.46 |
| PostgreSQL | 18.7 |
| Redis | 7.4.12 (cache, queue, sessions, locks) |
| Auth | Laravel Sanctum (API tokens) |
| Mail | Mailpit |
| Tests | Pest 4.7 (PHPUnit 12.5), on PostgreSQL |
| Quality | Pint 1.32 (strict types enforced), Larastan 3.16 (level 6), `composer audit` |

## Setup

Requirements: Docker and `make`.

```bash
make setup
```

This one command does the following:
- copies `.env.example` to `.env`
- installs dependencies
- generates the app key and the webhook secret if they are missing
- starts the containers and waits for PostgreSQL
- validates the environment
- runs migrations and seeds the demo data

It is **safe to re-run** because it never drops data. `make reset` is the deliberately destructive rebuild, and it asks for confirmation.

Then, in two more terminals:

```bash
make worker     # queue worker: payments, emails, refunds, waitlist, reports
make schedule   # scheduler: releases lapsed holds every minute
```

| Service | URL |
|---|---|
| API | http://localhost:8080/api/v1 |
| API docs | http://localhost:8080/docs/api |
| Health check | http://localhost:8080/up |
| Mailpit (emails) | http://localhost:8025 |

You can change the ports in `.env` (`APP_PORT`, `FORWARD_DB_PORT`, and so on).

## Demo credentials

The seeder creates these accounts (it is idempotent). **These passwords are for the demo only.**

| Role | Email | Password |
|---|---|---|
| Admin | `admin@event-ticketing.test` | `password` |
| Organiser | `organiser1@event-ticketing.test`, `organiser2@event-ticketing.test` | `password` |
| Attendee | `attendee1@event-ticketing.test` … `attendee20@event-ticketing.test` | `password` |

Public registration **always** creates an attendee. Organiser and admin accounts exist only through the seeder.

The seeded events are:
- published events
- draft events
- a past event
- an event starting in 12 hours, so the cancellation window for paid bookings is closed
- a **5-seat event** for the stampede demo
- a genuinely **sold-out** event, for the waitlist

## API

Every error has the same shape: `{"error": {"code": "SOLD_OUT", "message": "..."}}`. Validation errors also include `fields`.

| Method | Path | Who | Notes |
|---|---|---|---|
| POST | `/api/v1/register` | guest | always an attendee |
| POST | `/api/v1/login` | guest | rate limited by email and by IP |
| POST | `/api/v1/logout` | user | revokes the current token |
| GET | `/api/v1/me`, `/api/v1/tokens` | user | |
| DELETE | `/api/v1/tokens/{id}` | user | own tokens only; another user's token returns 404 |
| GET | `/api/v1/events` | public | filters `from`, `to`, `venue`, `max_price_paise`, `q`; paginated, cached, rate limited |
| GET | `/api/v1/events/{id}` | public | drafts are visible only to their organiser |
| GET | `/api/v1/posters/{id}` | signed URL | temporary signed link, valid for 15 minutes |
| GET | `/api/v1/organiser/events` | organiser | own events |
| POST | `/api/v1/events` | organiser | created as a draft |
| PATCH | `/api/v1/events/{id}` | owner | capacity can't go below seats held or sold |
| POST | `/api/v1/events/{id}/publish` | owner | |
| POST | `/api/v1/events/{id}/poster` | owner | multipart field `poster` |
| POST | `/api/v1/bookings` | attendee | **`Idempotency-Key` header required**; returns 201 with the hold |
| GET | `/api/v1/bookings`, `/api/v1/bookings/{id}` | owner | someone else's booking returns 404 |
| POST | `/api/v1/bookings/{id}/pay` | owner | returns 202; the webhook confirms the booking |
| POST | `/api/v1/bookings/{id}/cancel` | owner | paid bookings: up to 24 hours before the event; unpaid holds: any time |
| POST/DELETE | `/api/v1/events/{id}/waitlist` | attendee | joining is only possible while the event is sold out |
| POST | `/api/v1/webhooks/payments` | HMAC | `X-Signature: t=…,v1=…` |
| GET | `/api/v1/admin/stats[?event_id=]` | admin | tickets sold and revenue, cached |
| POST | `/api/v1/admin/events/{id}/reports` | admin | returns 202 and queues the CSV job |
| GET | `/api/v1/admin/reports/{id}[/download]` | requesting admin only | |

## How the guarantees are enforced

### No overselling: transactions and row locks

Every operation that changes inventory runs in `DB::transaction()` and locks rows in a single, fixed order:

```
Event row  ->  Booking row  ->  Payment row
```

The **event row is the serialisation point**: the hold, expiry, cancellation, payment confirmation and capacity changes for one event all queue on it. Because the order is always the same, two operations can't deadlock. Each operation re-reads its rows *after* taking the lock and makes its decisions only on those locked copies.

A database `CHECK (available_seats >= 0 AND available_seats <= total_seats)` is the last line of defence.

> **The proof.** `php artisan demo:stampede --seats=5 --concurrency=50` launches 50 separate PHP processes, each with its own PostgreSQL connection, and they all hit the event together. Exactly 5 bookings succeed and 45 get `SOLD_OUT`. In a test with the `lockForUpdate()` removed, the same race produced **12 to 13 bookings for 5 seats**. The CHECK constraint did not catch that, because each process wrote back the value it had read (a lost update). Only the lock prevents it.

### Holds expire, even if the scheduler is down

A hold lasts 10 minutes. Lapsed holds are released **lazily**, inside the hold, pay, cancel and webhook flows, while those flows hold the event lock. The `ReleaseExpiredHolds` job runs every minute as a recovery sweep. It is a unique job, uses `withoutOverlapping`, processes bookings in batches with `chunkById`, and runs a short transaction per booking. Seats are restored only on a status transition that is re-checked under the lock, so each hold's seats are restored **exactly once**.

### Idempotency: one booking per `Idempotency-Key`

The database decides whether a request can proceed. Redis is only a shortcut.

1. **Claim:** the middleware inserts a row into `idempotency_records`, which has a unique index on `(user_id, scope, key)`. If the insert succeeds, this request owns the key.
2. **Key already exists:**
   - completed, same payload hash: the stored response is replayed with the header `Idempotent-Replayed: true`
   - different payload hash: **409** `IDEMPOTENCY_KEY_REUSED`
   - still processing, lease not expired: **409** `REQUEST_IN_PROGRESS`
   - still processing, lease expired (the owner crashed): a single compare-and-set `UPDATE … WHERE owner_token = :seen AND locked_until <= now` makes exactly one contender the new owner
3. **Completion:** the stored response is written only `WHERE owner_token = :mine`. A request that lost ownership cannot overwrite the result.
4. **Final guard:** the `unique(user_id, idempotency_key)` index on bookings. Even when a takeover re-runs a request that had already committed its booking, there can be only one booking.

### Payments: no double charge, exactly-once webhooks

- **One row per payment attempt.** Two partial unique indexes (`UNIQUE (booking_id) WHERE status = 'succeeded'`, and the same for `'pending'`) allow at most one *successful* payment and at most one *in-flight* attempt per booking. Calling `/pay` again while an attempt is pending reuses it.
- **The provider deduplicates by our idempotency key**, so a retried charge returns the same transaction.
- **Webhook checks:**
  - an HMAC over the raw request body, with a timestamp tolerance, compared with `hash_equals`
  - the `processed_webhooks` table, which stops duplicate deliveries
  - an exact check of the amount and currency
- **A webhook acts only on the attempt named by its own transaction ID.** A delayed success for an earlier, failed attempt is refunded and never touches the booking or a newer attempt.
- **A late success**, after the hold lapsed, is refunded. The booking is not confirmed, and its released seats are never allocated to it again.

### No data leaks

- Policies return **404** for another user's booking or report, which hides that it exists. Bookings are always queried through `$user->bookings()`.
- Models only list user-editable fields in `#[Fillable]`. Roles, inventory, statuses and ownership are written only by services.
- Posters are stored on the private disk under random names and served only through temporary signed URLs. Uploads are validated by their actual content, not the client's MIME type.
- Logs record IDs only, never tokens, passwords, signatures or payloads. Every response carries an `X-Request-Id` for tracing.
- Startup checks stop the web server, queue workers and the scheduler from starting without `APP_KEY`, the database and Redis settings, or `PAYMENT_WEBHOOK_SECRET`.

### Caching

- **Public listing:** each page is cached under a key made of a version number and the normalised filters. Publishing or editing an event bumps the version. **Availability is never cached**: it is read live, in one query for the whole page. A test asserts the query count: 4 when the cache is cold, 1 when it is warm, whatever the page size.
- **Admin stats:** stored in Redis and rebuilt under an atomic `Cache::lock`. They are invalidated after commit whenever a booking is confirmed or cancelled, or a refund is requested.
  - **Tickets sold** is the total quantity of *confirmed* bookings.
  - **Revenue** is the total of *succeeded* payments, so refunds are excluded.

## Architecture

```
app/
  Enums/          Role, EventStatus, BookingStatus, PaymentStatus (with transition rules), ...
  DTOs/           readonly input objects (HoldTicketsData, CreateEventData, WebhookPayload, ...)
  ValueObjects/   Money (integer paise; property-hook formatter)
  Services/       BookingService, PaymentService, WebhookService, RefundService,
                  IdempotencyService, EventService, EventListingService, WaitlistService, StatsService
  Http/           thin controllers, Form Requests, API Resources, middleware
  Policies/       EventPolicy, BookingPolicy, ReportExportPolicy
  Events/ Listeners/   domain events dispatched after commit; email, waitlist, cache invalidation
  Jobs/           provider simulation, refunds, hold sweep, waitlist, CSV reports
```

Controllers validate input, build a DTO, call a service and return a resource. Every business rule lives in exactly one service.

**Modern PHP worth pointing at:**

| Feature | Where |
|---|---|
| Backed enums with `match` | `BookingStatus::canTransitionTo()` |
| Readonly DTO classes | `app/DTOs/*` |
| Property hook | `Money::$formatted` (a virtual property; `Money` isn't a `readonly class` because hooked properties can't be readonly) |
| Pipe operator (PHP 8.5) | `IdempotencyService::hashPayload()` |
| First-class callables | `GenerateSalesReport` (`$this->toRow(...)`) |
| `declare(strict_types=1)` | every file, enforced by Pint |

## Testing

```bash
make test        # everything (unit, feature, concurrency), on PostgreSQL
make test-fast   # skips the multi-process concurrency group
make ci          # Pint + Larastan + composer audit + tests: the same checks as CI
```

- **196 tests.** They run on PostgreSQL, never SQLite, because locking behaviour has to be tested on the real database.
- **Concurrency tests** (`tests/Concurrency`) spawn real PHP processes through Laravel's `Concurrency` process driver, and every process waits for a shared start time. They use `DatabaseTruncation` instead of `RefreshDatabase`, because data held inside an uncommitted transaction is invisible to other processes.
- The inventory invariant `available + held/sold = total` is asserted after every booking flow.

CI (`.github/workflows/ci.yml`) runs the same checks against PostgreSQL 18 and Redis services. It is not connected to a remote repository yet; `make ci` runs it locally.

## Demo console

`make setup` enables a **local-only** demo console at **http://localhost:8080/demo**. It's a single page with no build step: an API client with role switching, live seat counts, scenario buttons and a request log that shows every call's status, headers and body.

- Every user action goes through the **public API**, with the same auth, idempotency and policies.
- A few helpers under `/api/v1/demo/*` do only what a browser can't do itself:
  - sign provider webhooks (the secret stays on the server)
  - fast-forward a hold's clock
  - prepare stampede attendees
  - run the multi-process stampede
- The console and its helpers return **404** unless `DEMO_CONSOLE_ENABLED=true`, and they are **always** off in production.

See [DEMO.md](DEMO.md) for the run of show.

## Demo script

```bash
php artisan demo:stampede --seats=5 --concurrency=50   # no overselling under real concurrency
php artisan demo:webhook {payment} --replay            # duplicate delivery: processed once
php artisan demo:webhook {payment} --tamper            # 401 INVALID_SIGNATURE
php artisan demo:webhook {payment} --wrong-amount      # 422 AMOUNT_MISMATCH
php artisan demo:webhook {failed-attempt} --status=succeeded   # stale attempt: refunded, booking untouched
php artisan demo:expire-hold {booking}                 # lapse a hold now (late payment, then refund)
php artisan demo:failed-job                            # retries with backoff, then failed_jobs
php artisan demo:failed-job --recover && php artisan queue:retry all
```

Prefix each command with `./vendor/bin/sail` (or use `make shell`).
