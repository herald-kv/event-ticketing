# Event Ticketing

A backend ticket-booking platform. Organisers publish events with limited capacity, and attendees hold, pay for and cancel tickets. The system **never oversells, never double-charges, and never exposes one user's data to another**, even when many people book at the same time.

Booking is **quantity-based**: you request 2 tickets and the system reserves 2 seats from the event's inventory. There is no seat selection.

See [PLAN.md](PLAN.md) for the full design: schema, locking strategy, idempotency, payments and the phase plan.

## Stack

| Component | Version |
|---|---|
| PHP | 8.5.13 (Sail runtime `8.5`) |
| Laravel | 13.46 |
| MySQL | 8.4.13 LTS |
| Redis | 7.4.12 (cache, queue, sessions, locks) |
| Auth | Laravel Sanctum |
| Mail | Mailpit |
| Tests | Pest 4.7 (PHPUnit 12.5), against MySQL |
| Quality | Pint 1.32 (strict types enforced), Larastan 3.16 (level 6), `composer audit` |

## Setup

Requirements: Docker and `make`.

```bash
make setup
```

This copies `.env.example` to `.env`, installs dependencies, generates the app key and the webhook secret if they are missing, starts the containers, waits for MySQL, validates the environment, runs migrations and seeds the demo data.
It is **safe to re-run**: it never drops data. Use `make reset` for a deliberately destructive rebuild.

Then, in separate terminals:

```bash
make worker     # queue worker (emails, payments, waitlist, reports)
make schedule   # scheduler (expires unpaid holds every minute)
```

| Service | URL |
|---|---|
| API | http://localhost:8080/api |
| Health check | http://localhost:8080/up |
| Mailpit | http://localhost:8025 |

Ports can be changed in `.env` (`APP_PORT`, `FORWARD_DB_PORT`, ...).

## Development

```bash
make help       # list all targets
make test       # Pest test suite (MySQL)
make lint       # Pint formatting check  (make lint-fix to apply)
make stan       # Larastan, level 6
make audit      # composer audit
make ci         # everything CI runs, locally
```

CI (`.github/workflows/ci.yml`) runs the same checks against MySQL 8.4 and Redis service containers.

## Safeguards

- **Startup checks:** HTTP requests, queue workers and the scheduler refuse to start if a required variable (`APP_KEY`, DB, Redis, `PAYMENT_WEBHOOK_SECRET`) is missing. `php artisan app:check-env` runs the same check. Only names are reported, never values.
- **Strict models outside production:** lazy loading (N+1), silently discarded attributes and access to missing attributes all throw.
- **Queued work after commit:** `after_commit` is enabled on every queue connection, so jobs never run for a transaction that rolled back.
- **Tests run on MySQL**, never SQLite, because locking and concurrency behaviour must be tested on the real engine.

## Demo credentials

Created by `make setup` (the seeder is idempotent). **Demo-only passwords. Never use these anywhere real.**

| Role | Email | Password |
|---|---|---|
| Admin | `admin@event-ticketing.test` | `password` |
| Organiser | `organiser1@event-ticketing.test`, `organiser2@event-ticketing.test` | `password` |
| Attendee | `attendee1@event-ticketing.test` … `attendee20@event-ticketing.test` | `password` |

Public registration always creates an **attendee**. Organiser and admin accounts exist only through the seeder.

Seeded events include published and draft events, a past event, one starting within 24 hours (cancellation window closed), a **5-seat event for the stampede demo**, and a genuinely sold-out event (for the waitlist).

## Data model

Money is stored as integer **paise** (`price_paise`, `amount_paise`) and is never a float. The `Money` value object formats it, for example `₹1,499.00`.

| Guarantee | Enforced by |
|---|---|
| Inventory never negative or above capacity | `CHECK (available_seats >= 0 AND available_seats <= total_seats)` |
| One booking per user and Idempotency-Key | `unique(user_id, idempotency_key)` |
| At most one **successful** payment per booking | Unique generated column `success_guard` |
| At most one **in-flight** payment attempt per booking | Unique generated column `pending_guard` |
| A webhook event is processed once | `unique(provider_event_id)` |
| One waitlist entry per user per event | `unique(event_id, user_id)` |

**Mass assignment:** models only make user-editable fields fillable (`#[Fillable]`). Roles, inventory, statuses and ownership are system-managed and written only by service classes.
