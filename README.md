# Bank API

A tiny **in-memory** HTTP banking service: reset state, apply money events
(deposit / withdraw / transfer) and read balances. There is **no database** — account state
lives in process memory and is kept alive across requests by a **single resident Laravel Octane
(FrankenPHP) worker** (`--workers=1`).

## The contract

No `/api` prefix. Responses are intentionally **heterogeneous**: some are bare numbers, some are
JSON objects. They are reproduced byte-for-byte and never "normalized".

| Endpoint | Success | Error |
|---|---|---|
| `POST /reset` | `200`, body `OK` | — |
| `GET /balance?account_id=X` | `200`, **bare number** (e.g. `20`) | `404`, **bare `0`** if the account is missing |
| `POST /event` | `201`, JSON object | `404`, **bare `0`** if the origin account is missing |

`POST /event` body is `{"type": "...", "amount": <int ≥ 1>, ...}`:

- `deposit` → requires `destination`; **auto-creates** it; returns `{"destination":{"id","balance"}}`
- `withdraw` → requires `origin` (must exist); returns `{"origin":{"id","balance"}}`
- `transfer` → requires `origin` (must exist) and `destination` (auto-created); returns
  `{"origin":{...},"destination":{...}}`

Two auxiliary endpoints sit **outside** the graded spec and return ordinary JSON:

- `GET /` — a discovery document listing the endpoints.
- `GET /up` — the Laravel health check.

### The nine authoritative cases

These are the acceptance test; response shapes match **byte-for-byte**.

| # | Request | Response |
|---|---|---|
| 1 | `POST /reset` | `200 OK` |
| 2 | `GET /balance?account_id=1234` | `404 0` |
| 3 | `{"type":"deposit","destination":"100","amount":10}` | `201 {"destination":{"id":"100","balance":10}}` |
| 4 | `{"type":"deposit","destination":"100","amount":10}` | `201 {"destination":{"id":"100","balance":20}}` |
| 5 | `GET /balance?account_id=100` | `200 20` |
| 6 | `{"type":"withdraw","origin":"200","amount":10}` | `404 0` |
| 7 | `{"type":"withdraw","origin":"100","amount":5}` | `201 {"origin":{"id":"100","balance":15}}` |
| 8 | `{"type":"transfer","origin":"100","amount":15,"destination":"300"}` | `201 {"origin":{"id":"100","balance":0},"destination":{"id":"300","balance":15}}` |
| 9 | `{"type":"transfer","origin":"200","amount":15,"destination":"300"}` | `404 0` |

Behavioral notes baked into the table:

- Account `id` is a **string**; `balance` and `amount` are **integers**.
- `deposit` auto-creates the destination.
- `withdraw` / `transfer` on a **non-existent origin** → `404 0`, with **no mutation**.

## Requirements

- **PHP 8.5+** and **Composer**.
- **ngrok** — only for the live grading run (exposing the local server publicly).
- Octane fetches the **FrankenPHP** binary for you on first install; nothing else external is needed.

## Run locally

```bash
composer install
php artisan key:generate
php artisan octane:install --server=frankenphp   # first run only
bin/serve.sh 8000                                 # pins --workers=1
```

`bin/serve.sh` is the supported way to start the server. From a fresh clone, `bin/setup.sh` does
the install + key + FrankenPHP fetch + activates the commit hook in one shot.

> ### ⚠️ Always run with `--workers=1`
> The entire bank lives in **one process's memory**. A single resident worker is not a performance
> tuning — it is the **consistency model**. Two or more workers have **separate** memory, so balances
> would silently diverge between requests (a correctness bug). `bin/serve.sh` hard-pins `--workers=1`;
> do not override it.

## Run tests & quality gates

```bash
php artisan test       # Unit + Feature suites
composer gate          # pint (format) → phpstan L8 (static) → phpunit
```

### Quality gates

Every commit must clear three gates **in order** — enforced by the repo-tracked hook
`.githooks/pre-commit` (activated by `bin/setup.sh`, or manually with
`git config core.hooksPath .githooks`):

1. **Format** — `vendor/bin/pint --test`
2. **Static analysis** — `vendor/bin/phpstan analyse --no-progress` (Larastan, level 8)
3. **Tests** — `php artisan test` (Unit + Feature; zero failures, zero errors)

A red gate aborts the commit. `composer gate` runs the same three locally.

## Expose publicly (live grading)

```bash
# 1. start the app — single worker, so all requests share one in-memory bank
bin/serve.sh 8000

# 2. in a second terminal, open the public tunnel
ngrok config add-authtoken <token>     # free signup reduces the interstitial
ngrok http 8000

# 3. pre-flight all 9 rows against the public URL before handing it over
bin/smoke.sh https://<your-subdomain>.ngrok-free.app   # expects PASS=… FAIL=0
```

`bin/smoke.sh` fires **exactly one** request per row (so a status check never re-fires and
re-mutates) and asserts status + body for all nine rows; it exits non-zero on any failure.

> **ngrok free interstitial:** ngrok injects an HTML browser-warning page for *browser-like*
> requests. Clients sending `Accept: application/json` bypass it. If the grader receives HTML instead
> of JSON, that is the cause — add an authtoken; the JSON `Accept` path is normally unaffected.

## Architecture & design decisions

```
app/
├── Domain/                      ← PURE PHP. Zero Illuminate\* imports. Zero HTTP status codes.
│   ├── Account.php              entity: id, balance, credit(), debit(), positive-amount invariant
│   ├── Bank.php                 domain service: deposit/withdraw/transfer/balanceOf/reset
│   ├── Repositories/
│   │   └── AccountRepository.php   INTERFACE (find/save/reset) — the persistence seam
│   └── Exceptions/              AccountNotFound / InsufficientFunds / InvalidAmount
├── Infrastructure/
│   └── Persistence/
│       └── InMemoryAccountRepository.php   implements AccountRepository (the state holder)
├── Http/                        Controllers (thin) + Requests (validation) + Middleware (security)
└── Providers/AppServiceProvider.php   binds AccountRepository → InMemoryAccountRepository (singleton)
```

- **Domain ⊥ HTTP.** Everything under `app/Domain/**` is framework-free pure PHP: zero `Illuminate\*`
  imports, zero HTTP status codes. The domain unit tests extend plain `PHPUnit\Framework\TestCase`
  with **no app boot**, which proves the decoupling mechanically. HTTP shaping lives only in
  `app/Http/**` and `bootstrap/app.php`.

- **Persistence behind the `AccountRepository` interface (a deliberate departure).** `Bank` depends on
  the 3-method `AccountRepository` interface (`find` / `save` / `reset`), never on a concrete store.
  This Repository seam is a **conscious step beyond the minimal take-home** — the original brief treats
  it as over-engineering. It is kept here for industry-grade swap-ability: replacing the in-memory
  store with a durable one requires **zero** changes to `Bank`, the controllers, or the domain. The
  interface lives in `app/Domain/Repositories`; the only implementation today is
  `InMemoryAccountRepository` in `app/Infrastructure/Persistence`, itself framework-free pure PHP.

- **In-memory store via a single Octane worker.** The store is bound as a **singleton** in
  `AppServiceProvider` *and* listed in `config/octane.php` under `warm`. The singleton binding alone
  does not survive between Octane requests — the `warm` entry is what keeps one shared instance alive
  for the worker's lifetime.

- **Concurrency & atomicity — no locks by design.** PHP has no preemptive concurrency for user code:
  one process runs one request to completion, so a `read → check → mutate` block is never interrupted
  mid-way. With `--workers=1`, requests are strictly serialized → each operation is **atomic by
  construction**. There is no async I/O in the handlers, so even a coroutine driver would have no await
  point to interleave between check and mutate. A mutex would only guard concurrency the runtime
  precludes, so there is none.

- **Validate-before-mutate, atomically.** Every fallible operation checks all invariants *before* it
  writes. A rejected op leaves state **byte-identical** — no partial writes, no orphan account created
  by a failed withdraw/transfer. Reads are side-effect free: a missing account stays missing.

- **Minimal abstraction.** The single Repository seam is the *only* indirection. There are no DTOs, no
  Service/Strategy/handler layers — the three event types dispatch through one `match` in the
  controller. Each abstraction has to justify its place; speculative layering is treated as a defect.

- **Documented status codes** (the spec leaves these open; the choices are deliberate):

  | Situation | Code | Body |
  |---|---|---|
  | Account not found (balance / withdraw / transfer origin) | `404` | bare `0` (spec-defined) |
  | Insufficient funds | `422` | `{"error":"insufficient funds"}` |
  | Non-positive amount reaching the domain | `422` | `{"error":"invalid amount"}` |
  | Malformed input (bad/unknown `type`, `amount` not int ≥ 1, missing field) | `422` | Laravel validation envelope |

## Security

- **Input validation at the edge.** All external input is validated in a `FormRequest`
  (`EventRequest`); controllers consume `->validated()` only — never `$request->all()` into the domain
  (no mass-assignment). The domain then **re-validates** its own invariants independently
  (defense-in-depth).
- **Money is integers only** (minor units) — no floats anywhere; credit is guarded against integer
  overflow so a balance can never silently wrap.
- **Rate limiting.** A `throttle` limiter is applied to the `api` group — generous, but always present.
- **Security headers on every response:** `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`,
  `X-Permitted-Cross-Domain-Policies: none`.
- **No session/CSRF/cookie surface.** All endpoints live under the `api` group mounted at root;
  `routes/web.php` is empty.
- **Secrets hygiene.** `APP_DEBUG=false` by default; responses never leak stack traces or framework
  internals beyond the documented envelopes. Only `.env.example` is tracked — no credentials in code,
  tests, or fixtures.
- **`--workers=1`** is itself part of the safety model (see the warning above).

## Out of scope

- **Durability.** State is in-memory and lost on restart. A durable store plugs in at the
  `AccountRepository` seam — add a DB-backed implementation (and wire it in `AppServiceProvider`) with
  no change to `Bank` or the domain.
- **Authentication / authorization.** No identity layer; every caller is trusted. Would be added as
  middleware on the `api` group plus a token/credential check.
- **Horizontal scale.** The single-worker model is the consistency guarantee, so the app does not
  scale out as-is. Scaling would externalize the store (DB transaction with `SELECT … FOR UPDATE`, or
  atomic Redis ops) behind the same repository interface.

## Open questions for the reviewer

- **Insufficient funds → `422`** (`{"error":"insufficient funds"}`) — the spec does not define a code;
  `422 Unprocessable Entity` is the chosen mapping.
- **Transfer-to-self** is treated as a net-zero no-op (credit then debit the same account).
- **Negative / zero amounts** are rejected at validation (`amount` must be an integer ≥ 1), and again
  in the domain (`InvalidAmountException`).
- **Numeric vs string ids** — account `id` is treated as a **string** throughout (e.g. `"100"`), per
  the contract.
