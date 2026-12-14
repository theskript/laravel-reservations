# laravel-reservations

A small Laravel API for reserving one-hour time slots, built as a demonstration of the same rules as the FastAPI [reservation-api](https://github.com/theskript/reservation-api) in a second framework: one live reservation per slot enforced by the database, idempotent creation, holds that expire, optimistic concurrency and errors as `application/problem+json`. It uses SQLite in the tests. The partial index uses syntax PostgreSQL accepts, but the code has not been run against PostgreSQL. All data is invented.

## The problem

Two people ask for the same slot at the same moment, a client retries a request after a timeout, a hold is forgotten, or a stale screen confirms something that has since changed. Each of these has to resolve to one clear outcome without a lock held in application memory.

## Design

- **Exclusivity lives in the database.** A partial unique index on `(resource_id, slot_start)` where `status` is `held` or `confirmed` (migration `2026_12_13_000000_create_reservations_tables.php`) allows one live row per slot. The service inserts and turns `UniqueConstraintViolationException` into `slot_taken`. Cost: control flow depends on an integrity error, and the engine must support partial indexes (SQLite and PostgreSQL do; MySQL does not).
- **Holds expire lazily.** There is no scheduled job. A read reports a `held` row past `held_until` as `expired`, and a create first marks stale holds for that slot as `expired` in the same transaction. Cost: a stale row stays `held` in storage until a write touches its slot.
- **Idempotency records share the reservation's transaction.** The `Idempotency-Key` is bound to a hash of the normalised request, so equivalent spellings of one slot time replay, and reusing a key with a different body is `idempotency_conflict`. A replay returns the stored response with `Idempotent-Replay: true`. If two requests with one key race, the loser catches the key's unique violation and answers from the winner's record. Cost: the table is never pruned.
- **Confirm uses `If-Match` with the integer version.** The update is one statement guarded by version, status and expiry, so a stale screen cannot confirm over newer state. Missing header is 428, wrong version 412, expired hold 409 `hold_expired`, anything else not held 409 `invalid_state`. Cancel is unconditional and idempotent.
- **Errors are `application/problem+json`** with a stable `code`, from one `ProblemException`, including validation, 404 and 405 on `api/*`.
- **The clock is Laravel's test clock.** Time-dependent behavior is tested with `Date::setTestNow`, so expiry is checked at the exact second.

## Run

Needs PHP 8.3 or later (`composer.json` requires `^8.3`) and Composer. CI runs the tests on PHP 8.4 only, so 8.3 is not tested.

```sh
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
php artisan serve
php artisan test
```

| Method and path | Purpose | Notes |
| --- | --- | --- |
| `POST /api/reservations` | Hold a slot | Header `Idempotency-Key` (8-64 characters). Body `{resource_id, slot_start, customer_ref}`. 201, or 200 with `Idempotent-Replay: true` |
| `GET /api/reservations/{id}` | Read | A hold past its time reads as `expired` |
| `POST /api/reservations/{id}/confirm` | Confirm | Header `If-Match: <version>` |
| `POST /api/reservations/{id}/cancel` | Cancel | Idempotent; frees the slot |

Slots are one hour long, on the hour, between 08:00 and 18:00 UTC, and in the future.

## What the tests measure

Hold creation, replay, equivalent spellings, key conflict, `slot_taken`, seven kinds of invalid input, missing or short keys, expiry and reuse of an expired slot, the confirm preconditions, confirm after expiry, cancel and reuse, 404 and 405 problems, and two direct database checks: the database itself refuses a second live row, and cancelled or expired rows do not block a slot.

## What the tests do not show

- Everything runs in one process against in-memory SQLite. Concurrent requests, a second server and PostgreSQL are not exercised.
- The race on a single idempotency key is handled in code but not tested.
- No authentication, authorization, rate limiting or availability listing.
- Expired holds and idempotency records are never cleaned up.

## Licence

MIT. See `LICENSE`.
