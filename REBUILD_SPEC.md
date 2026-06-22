# Bank API — Ground-Up Rebuild Specification

> **Purpose of this file.** A single, self-contained blueprint to rebuild this project from an
> empty directory, commit by commit, with **green gates enforced from commit 0**. Every section
> needed to replicate the app — what it is, why each decision was made, exact file contents, the
> commit sequence, and the gate that makes a red commit *impossible* — lives here. If you follow it
> top to bottom you reproduce the working application without reading any other file.

---

## 1. What this project is

An **in-memory Bank API**: a tiny HTTP service that resets state, applies money events
(deposit / withdraw / transfer), and reads balances. There is **no database** — account state lives
in process memory and is kept alive across requests by a **single resident Laravel Octane
(FrankenPHP) worker**.

It originated as a **senior software-engineer take-home assignment**. The grading rubric is the real
spec, and it optimizes for a specific thing:

- **Correctness, state consistency, clarity, simplicity** — *not* sophistication.
- *"Unjustified complexity"* is an explicit **fail signal**. The rubric grades the *appropriate use —
  or non-use — of abstractions* and *the ability to keep things simple*.

**The seniority signal here is restraint.** The project deliberately omits Repository / DTO / Service
/ Strategy layers and builds the smallest thing that is correct, consistent, well-separated, and
tested. Every abstraction that exists must justify itself or be deleted.

### Goals (Definition of Done)

| Rubric requirement | How it is met |
|---|---|
| Correct, consistent logic | `Bank` domain + unit tests |
| No `GET` mutates state | `balanceOf()` is read-only + a dedicated test asserts stability |
| Operations persist in the store | Octane single-worker shared `Bank` singleton |
| Transfers update origin+destination, atomically | single `transfer()`, validate-before-mutate, single worker |
| Flow tests + ≥1 error test | feature full-flow + 404 + 422 tests |
| Simple code, no needless abstractions | `match` dispatch; no Repo/DTO/Strategy |
| Business logic separated from HTTP | framework-free `app/Domain` vs `app/Http` |
| Runs easily from the README | one `octane:start` line |
| README explains run + decisions | see §11 |
| Coherent commits that each compile | the gated commit sequence in §9 |

---

## 2. The API contract (source of truth — memorize this)

**No `/api` prefix.** Responses are intentionally **heterogeneous**: some are bare numbers, some are
JSON objects. Reproduce them byte-for-byte; do not "normalize" them.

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

### The nine authoritative cases (the automated suite)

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

**Behavioral notes baked into the table:**
- Account `id` is a **string**; `balance` and `amount` are **integers**.
- `deposit` auto-creates the destination.
- `withdraw` / `transfer` on a **non-existent origin** → `404 0`, **no mutation**.

### Spec-undefined paths we *decide* (documented; never hit by the 9 cases)

| Situation | Code | Body |
|---|---|---|
| Account not found (balance / withdraw / transfer origin) | `404` | bare `0` (spec-defined) |
| Insufficient funds | `422` | `{"error":"insufficient funds"}` |
| Non-positive amount reaching the domain | `422` | `{"error":"invalid amount"}` |
| Malformed input (bad/unknown `type`, `amount` not int ≥ 1, missing field) | `422` | Laravel validation envelope |

---

## 3. Tech stack & exact versions

| Component | Version / choice | Why |
|---|---|---|
| Language | **PHP `^8.5`** | Modern PHP: `readonly`, constructor promotion, `??=`, `match`, throw-expressions. |
| Framework | **Laravel `^13.8`** (built against `v13.16.1`) | Common in fintech back-ends; kept minimal; domain stays framework-free. |
| Runtime | **Laravel Octane `^2.17` + FrankenPHP**, `--workers=1` | Resident app keeps in-memory state alive across requests. |
| Formatter | **Laravel Pint `^1.27`** | Style gate. |
| Tests | **PHPUnit `^12.5.12`** (`php artisan test`) | Unit + Feature suites. |
| Dev extras | `nunomaduro/collision ^8.6`, `laravel/pail ^1.2.5`, `mockery/mockery ^1.6` | Default Laravel dev tooling. |
| Public exposure | **ngrok** | Only for the live grading run. |

> Octane downloads the FrankenPHP binary on `octane:install` — no separate install needed.
> The README states `PHP 8.5+` and `composer.json` pins `^8.5`; honor that even though Laravel 13 runs
> on lower minors.

---

## 4. Architecture

One boundary matters: **domain (pure PHP) ⊥ HTTP transport.** That seam is exactly what the rubric
grades (*"business logic separated from the HTTP layer"*).

```
bank-api/
├── app/
│   ├── Domain/                      ← PURE PHP. Zero Illuminate\* imports.
│   │   ├── Account.php              entity: id, balance, credit(), debit(), positive-amount invariant
│   │   ├── Bank.php                 store + ops: deposit/withdraw/transfer/balanceOf/reset
│   │   └── Exceptions/
│   │       ├── AccountNotFoundException.php      (extends RuntimeException)
│   │       ├── InsufficientFundsException.php    (extends RuntimeException)
│   │       └── InvalidAmountException.php         (extends InvalidArgumentException)
│   ├── Http/
│   │   ├── Controllers/BankController.php   thin: parse → call Bank → format response
│   │   ├── Controllers/IndexController.php  GET / discovery document
│   │   └── Requests/EventRequest.php        input validation (type/amount/fields)
│   └── Providers/AppServiceProvider.php     binds Bank as a singleton
├── routes/
│   ├── api.php                      /, /reset, /event, /balance  (apiPrefix = '')
│   └── web.php                      intentionally empty (no stateful web routes)
├── bootstrap/app.php                apiPrefix '' + health '/up' + exception→HTTP mapping
├── config/octane.php                Bank added to `warm`
├── tests/
│   ├── Unit/BankTest.php            domain only, NO app boot (proves decoupling)
│   └── Feature/BankApiTest.php      the 9 rows + full flow + GET-no-side-effect + 422 paths
├── bin/setup.sh                     one-shot local setup
├── bin/smoke.sh                     curls all 9 rows against a live URL
└── README.md
```

**Why the domain is framework-free:** the unit tests instantiate `Bank` directly and
`extends PHPUnit\Framework\TestCase` (not Laravel's `Tests\TestCase`). If the domain tests don't need
to boot Laravel, the separation is *real*, not cosmetic.

---

## 5. Key design decisions (and the reasoning)

1. **Domain ⊥ HTTP.** `app/Domain/` imports zero `Illuminate\*`, references no status codes. HTTP
   shaping and status codes live only in `app/Http/` and `bootstrap/app.php`.

2. **In-memory store via one Octane worker.** Plain `artisan serve` / PHP-FPM rebuilds the app each
   request and loses state — the #1 rubric red flag ("changes not persisted"). A single resident Octane
   worker keeps **one** shared `Bank`. Because Octane shallow-clones the application per request, the
   `Bank` singleton is added to `config/octane.php`'s **`warm`** array so its instance is pre-resolved
   on the base worker and shared **by reference** into every request. *Singleton binding alone is not
   enough — the `warm` entry is what makes state survive.*

3. **Atomicity without locks.** PHP runs one request to completion per worker; with `--workers=1`
   requests serialize, so `read → check → mutate` is never interleaved. Every operation validates
   **before** mutating, so a failed op leaves state exactly as it was. We add **no mutex** — it would
   guard against concurrency the runtime precludes (the over-engineering the rubric flags). The
   assumption is documented instead.

4. **`match($type)` dispatch in the controller.** Three operations don't warrant a Strategy/handler
   hierarchy. A `match` is the right-sized non-abstraction.

5. **No Repository / DTO / Service layer — on purpose.** Importing a heavy pattern stack for three
   operations is the "complex architecture without need" red flag. Restraint is the design choice.

6. **Small domain exceptions mapped to HTTP in one place** (`bootstrap/app.php`). Keeps the domain
   ignorant of HTTP; transport owns the mapping.

7. **Routes in `routes/api.php` with `apiPrefix: ''`.** Mounts endpoints at root with the `api`
   middleware group → **no CSRF, no session**. Putting them in `web.php` would apply CSRF and break
   `POST /event` and `POST /reset`. `web.php` is left intentionally empty.

8. **`shouldRenderJsonWhen(fn () => true)`.** A pure JSON API mounted at root: render errors (e.g.
   validation 422) as JSON instead of redirecting "back."

### Known trade-offs to document (from the code review), not to "fix"

- The whole correctness model depends on `--workers=1`, which **nothing in code enforces**. Documented
  loudly in the README. (A production hardening would be a `WorkerStarting` listener that refuses to
  serve when resident workers > 1.)
- `GET /balance` with no `account_id` casts `null → '' → balanceOf('')` → `404 0`; a missing param is
  indistinguishable from a missing account. Acceptable under the bare spec.
- IDs are validated as `string`; the official examples send quoted IDs (`"100"`), so this passes. If a
  grader sends numeric IDs (`100`), the `string` rule would 422. Documented assumption.

---

## 6. The green-gate contract (the core of this rebuild)

> **Hard requirement: no commit is possible unless every gate is green — starting at commit 0.**

### 6.1 The gates

A commit is allowed **only if all of these pass**, in order:

1. **Format** — `vendor/bin/pint --test` (no style drift; fails if any file would be reformatted).
2. **Tests** — `php artisan test` (Unit + Feature suites; zero failures, zero errors).

Optional belt-and-suspenders (cheap, recommended): `composer validate --strict` and a `php -l` lint
of staged `*.php`. The two gates above are the mandatory ones.

### 6.2 How the gate is enforced (versioned pre-commit hook)

Use a **repo-tracked** hook directory so the gate travels with the clone and cannot be bypassed by a
fresh checkout. Do **not** rely on the un-tracked `.git/hooks/`.

Create `.githooks/pre-commit` (committed to the repo):

```bash
#!/usr/bin/env bash
# Green-gate: block any commit that is not formatted and fully green.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

echo "▶ gate 1/2: pint --test"
vendor/bin/pint --test

echo "▶ gate 2/2: php artisan test"
php artisan test

echo "✓ all gates green — commit allowed"
```

Activate it (one line, run once per clone; also done by `bin/setup.sh`):

```bash
git config core.hooksPath .githooks
chmod +x .githooks/pre-commit
```

**Why this makes commit 0 green-by-construction:** the very first commit *includes* `.githooks/` and
its `core.hooksPath` is set **before** `git commit` is first run. When you commit the scaffold, the
hook fires, runs Pint + the (passing, default) test suite, and only then lets the commit through. A
fresh Laravel scaffold is already Pint-clean and its example tests pass, so commit 0 is green. From
that point on, every subsequent commit must clear the same bar.

> CI mirror (optional but recommended): run the identical two commands in CI so a `--no-verify`
> bypass is still caught upstream.

### 6.3 The rule that keeps every commit green

The gate runs **whatever tests currently exist**. So the build order obeys two invariants:

- **Never commit a test that references code that does not yet exist** → add production code in a
  commit, then its tests in a later commit (or the same one).
- **Never commit a route whose target class is unresolvable** → create controllers/requests *before*
  the routes that reference them.

These two rules are why the commit sequence in §9 orders things the way it does.

---

## 7. Full source listings (exact file contents)

Everything below is hand-written application code. Reproduce verbatim. Every PHP file under `app/`,
`routes/`, `tests/`, and `bootstrap/` declares `strict_types=1` **except** the two framework-scaffold
files left as-is (`AppServiceProvider.php` — note: the review flags this as a minor inconsistency; you
may add `declare(strict_types=1)` to it for uniformity).

### 7.1 Domain — `app/Domain/Exceptions/AccountNotFoundException.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use RuntimeException;

final class AccountNotFoundException extends RuntimeException
{
    public function __construct(public readonly string $accountId)
    {
        parent::__construct("Account not found: {$accountId}");
    }
}
```

### 7.2 Domain — `app/Domain/Exceptions/InsufficientFundsException.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use RuntimeException;

final class InsufficientFundsException extends RuntimeException
{
    public function __construct(public readonly string $accountId)
    {
        parent::__construct("Insufficient funds in account: {$accountId}");
    }
}
```

### 7.3 Domain — `app/Domain/Exceptions/InvalidAmountException.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use InvalidArgumentException;

final class InvalidAmountException extends InvalidArgumentException
{
    public function __construct(public readonly int $amount)
    {
        parent::__construct("Amount must be a positive integer, got: {$amount}");
    }
}
```

> Note: `InvalidAmountException` extends `InvalidArgumentException` (bad argument), the other two
> extend `RuntimeException` (bad runtime state). Deliberate; documentable.

### 7.4 Domain — `app/Domain/Account.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exceptions\InsufficientFundsException;
use App\Domain\Exceptions\InvalidAmountException;

final class Account
{
    public function __construct(
        private readonly string $id,
        private int $balance = 0,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function balance(): int
    {
        return $this->balance;
    }

    public function credit(int $amount): void
    {
        $this->guardPositive($amount);

        $this->balance += $amount;
    }

    public function debit(int $amount): void
    {
        $this->guardPositive($amount);

        if ($amount > $this->balance) {
            throw new InsufficientFundsException($this->id);   // check BEFORE mutating
        }

        $this->balance -= $amount;
    }

    private function guardPositive(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidAmountException($amount);   // invariant lives in the domain
        }
    }
}
```

### 7.5 Domain — `app/Domain/Bank.php`

```php
<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exceptions\AccountNotFoundException;

final class Bank
{
    /** @var array<string, Account> */
    private array $accounts = [];

    public function reset(): void
    {
        $this->accounts = [];
    }

    public function balanceOf(string $id): int
    {
        return $this->get($id)->balance();   // read-only: no side effect
    }

    public function deposit(string $destination, int $amount): Account
    {
        $account = $this->accounts[$destination] ?? new Account($destination);
        $account->credit($amount);                          // throws before we persist a new account
        $this->accounts[$destination] = $account;

        return $account;
    }

    public function withdraw(string $origin, int $amount): Account
    {
        $account = $this->get($origin);   // 404 if missing
        $account->debit($amount);         // 422 if insufficient; balance untouched on throw

        return $account;
    }

    /** @return array{origin: Account, destination: Account} */
    public function transfer(string $origin, string $destination, int $amount): array
    {
        $from = $this->get($origin);      // 404 if missing — BEFORE any mutation
        $from->debit($amount);            // funds checked first; throw leaves state intact
        $to = $this->accounts[$destination] ??= new Account($destination);
        $to->credit($amount);

        return ['origin' => $from, 'destination' => $to];
    }

    private function get(string $id): Account
    {
        return $this->accounts[$id] ?? throw new AccountNotFoundException($id);
    }
}
```

> The review flags two get-or-create idioms in one class (`?? … =` in `deposit`, `??=` in
> `transfer`). Both correct; harmonizing is optional polish, not required.

### 7.6 Provider — `app/Providers/AppServiceProvider.php`

```php
<?php

namespace App\Providers;

use App\Domain\Bank;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Bank::class);
    }

    public function boot(): void
    {
        //
    }
}
```

### 7.7 HTTP — `app/Http/Requests/EventRequest.php`

```php
<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:deposit,withdraw,transfer'],
            'amount' => ['required', 'integer', 'min:1'],
            'destination' => ['required_if:type,deposit,transfer', 'string'],
            'origin' => ['required_if:type,withdraw,transfer', 'string'],
        ];
    }
}
```

### 7.8 HTTP — `app/Http/Controllers/BankController.php`

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Account;
use App\Domain\Bank;
use App\Http\Requests\EventRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BankController
{
    public function reset(Bank $bank): Response
    {
        $bank->reset();

        return response('OK', 200);
    }

    public function balance(Request $request, Bank $bank): Response
    {
        $balance = $bank->balanceOf((string) $request->query('account_id'));   // throws → 404 0

        return response((string) $balance, 200);                               // bare number
    }

    public function event(EventRequest $request, Bank $bank): JsonResponse
    {
        $data = $request->validated();

        $body = match ($data['type']) {
            'deposit' => ['destination' => $this->present($bank->deposit($data['destination'], $data['amount']))],
            'withdraw' => ['origin' => $this->present($bank->withdraw($data['origin'], $data['amount']))],
            'transfer' => $this->presentPair($bank->transfer($data['origin'], $data['destination'], $data['amount'])),
        };

        return response()->json($body, 201);
    }

    private function present(Account $account): array
    {
        return ['id' => $account->id(), 'balance' => $account->balance()];   // serialization in transport
    }

    /** @param array{origin: Account, destination: Account} $pair */
    private function presentPair(array $pair): array
    {
        return [
            'origin' => $this->present($pair['origin']),
            'destination' => $this->present($pair['destination']),
        ];
    }
}
```

### 7.9 HTTP — `app/Http/Controllers/IndexController.php`

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

final class IndexController
{
    /**
     * API root: a small discovery document describing the available endpoints.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'name' => config('app.name'),
            'endpoints' => [
                'reset' => ['method' => 'POST', 'uri' => '/reset'],
                'event' => ['method' => 'POST', 'uri' => '/event'],
                'balance' => ['method' => 'GET', 'uri' => '/balance?account_id={id}'],
                'health' => ['method' => 'GET', 'uri' => '/up'],
            ],
        ]);
    }
}
```

### 7.10 Routes — `routes/api.php`

```php
<?php

use App\Http\Controllers\BankController;
use App\Http\Controllers\IndexController;
use Illuminate\Support\Facades\Route;

Route::get('/', IndexController::class);
Route::post('/reset', [BankController::class, 'reset']);
Route::post('/event', [BankController::class, 'event']);
Route::get('/balance', [BankController::class, 'balance']);
```

### 7.11 Routes — `routes/web.php`

```php
<?php

/*
 * No stateful web routes. This is a pure JSON API: the root discovery
 * document and every endpoint live in routes/api.php (the `api` middleware
 * group), so requests never touch session/cookie middleware.
 */
```

### 7.12 Bootstrap — `bootstrap/app.php`

```php
<?php

use App\Domain\Exceptions\AccountNotFoundException;
use App\Domain\Exceptions\InsufficientFundsException;
use App\Domain\Exceptions\InvalidAmountException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Pure JSON API mounted at root: always render errors as JSON
        // (e.g. validation failures → 422) rather than redirecting back.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        $exceptions->render(
            fn (AccountNotFoundException $e) => response('0', 404)               // spec: 404 0
        );

        $exceptions->render(
            fn (InsufficientFundsException $e) => response()->json(['error' => 'insufficient funds'], 422)
        );

        $exceptions->render(
            fn (InvalidAmountException $e) => response()->json(['error' => 'invalid amount'], 422)
        );
    })->create();
```

### 7.13 Octane — `config/octane.php` (only the change from the published default)

In the `warm` array, append `Bank::class` (and import it at the top):

```php
use App\Domain\Bank;

// ...

'warm' => [
    ...Octane::defaultServicesToWarm(),

    // Pre-resolve the in-memory Bank on the base worker so its singleton
    // instance is shared (by reference) into every per-request app clone,
    // letting account state persist across requests. See README.
    Bank::class,
],
```

Leave the `flush` array empty of `Bank` (flushing it would defeat persistence).

### 7.14 Tests — `tests/Unit/BankTest.php` (pure PHPUnit, NO app boot)

```php
<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Bank;
use App\Domain\Exceptions\AccountNotFoundException;
use App\Domain\Exceptions\InsufficientFundsException;
use App\Domain\Exceptions\InvalidAmountException;
use PHPUnit\Framework\TestCase;

final class BankTest extends TestCase
{
    public function test_deposit_creates_account_and_sets_balance(): void
    {
        $bank = new Bank;
        $account = $bank->deposit('100', 10);

        $this->assertSame('100', $account->id());
        $this->assertSame(10, $account->balance());
        $this->assertSame(10, $bank->balanceOf('100'));
    }

    public function test_deposit_into_existing_account_accumulates(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 10);
        $bank->deposit('100', 10);

        $this->assertSame(20, $bank->balanceOf('100'));
    }

    public function test_withdraw_reduces_balance(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 20);
        $account = $bank->withdraw('100', 5);

        $this->assertSame(15, $account->balance());
        $this->assertSame(15, $bank->balanceOf('100'));
    }

    public function test_withdraw_from_missing_account_throws(): void
    {
        $bank = new Bank;

        $this->expectException(AccountNotFoundException::class);
        $bank->withdraw('200', 10);
    }

    public function test_withdraw_with_insufficient_funds_throws_and_keeps_balance(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 5);

        try {
            $bank->withdraw('100', 10);
            $this->fail('expected InsufficientFundsException');
        } catch (InsufficientFundsException) {
            $this->assertSame(5, $bank->balanceOf('100'));   // unchanged
        }
    }

    public function test_transfer_moves_funds_between_accounts(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 15);
        $result = $bank->transfer('100', '300', 15);

        $this->assertSame(0, $result['origin']->balance());
        $this->assertSame(15, $result['destination']->balance());
        $this->assertSame(0, $bank->balanceOf('100'));
        $this->assertSame(15, $bank->balanceOf('300'));
    }

    public function test_transfer_from_missing_origin_throws_and_mutates_nothing(): void
    {
        $bank = new Bank;

        try {
            $bank->transfer('200', '300', 15);
            $this->fail('expected AccountNotFoundException');
        } catch (AccountNotFoundException) {
            // destination must not have been created
            $this->expectException(AccountNotFoundException::class);
            $bank->balanceOf('300');
        }
    }

    public function test_transfer_with_insufficient_funds_leaves_state_intact(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 5);

        try {
            $bank->transfer('100', '300', 15);
            $this->fail('expected InsufficientFundsException');
        } catch (InsufficientFundsException) {
            $this->assertSame(5, $bank->balanceOf('100'));   // origin unchanged
            $this->expectException(AccountNotFoundException::class);
            $bank->balanceOf('300');                          // destination not created
        }
    }

    public function test_balance_of_missing_account_throws(): void
    {
        $bank = new Bank;

        $this->expectException(AccountNotFoundException::class);
        $bank->balanceOf('1234');
    }

    public function test_reset_clears_all_state(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 10);
        $bank->reset();

        $this->expectException(AccountNotFoundException::class);
        $bank->balanceOf('100');
    }

    public function test_balance_of_has_no_side_effect(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 10);

        $first = $bank->balanceOf('100');
        $second = $bank->balanceOf('100');

        $this->assertSame(10, $first);
        $this->assertSame($first, $second);   // reads are stable / non-mutating
    }

    public function test_deposit_rejects_non_positive_amount(): void
    {
        $bank = new Bank;

        $this->expectException(InvalidAmountException::class);
        $bank->deposit('100', 0);
    }

    public function test_rejected_deposit_creates_no_account(): void
    {
        $bank = new Bank;

        try {
            $bank->deposit('100', -5);
            $this->fail('expected InvalidAmountException');
        } catch (InvalidAmountException) {
            $this->expectException(AccountNotFoundException::class);
            $bank->balanceOf('100');                          // nothing was persisted
        }
    }

    public function test_withdraw_rejects_non_positive_amount_and_keeps_balance(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 10);

        try {
            $bank->withdraw('100', -5);
            $this->fail('expected InvalidAmountException');
        } catch (InvalidAmountException) {
            $this->assertSame(10, $bank->balanceOf('100'));   // unchanged
        }
    }

    public function test_transfer_rejects_non_positive_amount_and_mutates_nothing(): void
    {
        $bank = new Bank;
        $bank->deposit('100', 10);

        try {
            $bank->transfer('100', '300', 0);
            $this->fail('expected InvalidAmountException');
        } catch (InvalidAmountException) {
            $this->assertSame(10, $bank->balanceOf('100'));   // origin unchanged
            $this->expectException(AccountNotFoundException::class);
            $bank->balanceOf('300');                          // destination not created
        }
    }
}
```

### 7.15 Tests — `tests/Feature/BankApiTest.php` (HTTP level)

```php
<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Bank;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class BankApiTest extends TestCase
{
    public function test_official_suite_sequence(): void
    {
        // Row 1: reset
        $this->post('/reset')->assertStatus(200)->assertSee('OK');

        // Row 2: balance of unknown account -> 404 0
        $r = $this->getJson('/balance?account_id=1234');
        $r->assertStatus(404);
        $this->assertSame('0', $r->getContent());

        // Row 3: deposit 10 into 100 -> balance 10
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 10])
            ->assertStatus(201)
            ->assertExactJson(['destination' => ['id' => '100', 'balance' => 10]]);

        // Row 4: deposit 10 more into 100 -> balance 20
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 10])
            ->assertStatus(201)
            ->assertExactJson(['destination' => ['id' => '100', 'balance' => 20]]);

        // Row 5: balance of 100 -> 200 20 (bare number)
        $r = $this->getJson('/balance?account_id=100');
        $r->assertStatus(200);
        $this->assertSame('20', $r->getContent());

        // Row 6: withdraw from unknown origin -> 404 0
        $r = $this->postJson('/event', ['type' => 'withdraw', 'origin' => '200', 'amount' => 10]);
        $r->assertStatus(404);
        $this->assertSame('0', $r->getContent());

        // Row 7: withdraw 5 from 100 -> balance 15
        $this->postJson('/event', ['type' => 'withdraw', 'origin' => '100', 'amount' => 5])
            ->assertStatus(201)
            ->assertExactJson(['origin' => ['id' => '100', 'balance' => 15]]);

        // Row 8: transfer 15 from 100 to 300 -> origin 0, destination 15
        $this->postJson('/event', ['type' => 'transfer', 'origin' => '100', 'amount' => 15, 'destination' => '300'])
            ->assertStatus(201)
            ->assertExactJson([
                'origin' => ['id' => '100', 'balance' => 0],
                'destination' => ['id' => '300', 'balance' => 15],
            ]);

        // Row 9: transfer from unknown origin -> 404 0
        $r = $this->postJson('/event', ['type' => 'transfer', 'origin' => '200', 'amount' => 15, 'destination' => '300']);
        $r->assertStatus(404);
        $this->assertSame('0', $r->getContent());
    }

    public function test_get_balance_has_no_side_effect(): void
    {
        $this->post('/reset');
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 30]);

        $first = $this->getJson('/balance?account_id=100');
        $first->assertStatus(200);
        $this->assertSame('30', $first->getContent());

        $second = $this->getJson('/balance?account_id=100');
        $second->assertStatus(200);
        $this->assertSame('30', $second->getContent());   // unchanged after repeated reads
    }

    public function test_withdraw_with_insufficient_funds_returns_422(): void
    {
        $this->post('/reset');
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 5]);

        $this->postJson('/event', ['type' => 'withdraw', 'origin' => '100', 'amount' => 10])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'insufficient funds']);

        // state must be intact after the rejected withdraw
        $r = $this->getJson('/balance?account_id=100');
        $this->assertSame('5', $r->getContent());
    }

    public function test_invalid_event_input_is_rejected_422(): void
    {
        $this->post('/reset');

        $this->postJson('/event', ['type' => 'fly', 'destination' => '100', 'amount' => 10])
            ->assertStatus(422);                                   // unknown type
        $this->postJson('/event', ['type' => 'deposit', 'amount' => 10])
            ->assertStatus(422);                                   // missing destination
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 0])
            ->assertStatus(422);                                   // amount not >= 1
    }

    public function test_invalid_amount_from_domain_is_mapped_to_422(): void
    {
        Route::post('/_test/raw-deposit', fn (Bank $bank) => response()->json(
            $bank->deposit('100', -5)->balance()
        ));

        $this->postJson('/_test/raw-deposit')
            ->assertStatus(422)
            ->assertExactJson(['error' => 'invalid amount']);
    }
}
```

> **Why feature tests work without Octane:** Laravel reuses one app instance per test method, so the
> `Bank` singleton persists across multiple `$this->post()/$this->get()` calls **within** a test. The
> last feature test registers a throwaway route to reach the domain *bypassing* `EventRequest`, proving
> the boundary maps `InvalidAmountException` → 422 (closing the defense-in-depth loop).

### 7.16 Scripts — `bin/setup.sh`

```bash
#!/usr/bin/env bash
# One-shot local setup. From a fresh clone this:
#   1. creates .env from .env.example (if missing)
#   2. installs Composer dependencies
#   3. generates the application key
#   4. fetches the FrankenPHP binary (Octane)
#   5. activates the green-gate pre-commit hook
#
# When it finishes, start the server with:
#   php artisan octane:start --server=frankenphp --workers=1 --port=8000
set -euo pipefail
cd "$(dirname "$0")/.."

[ -f .env ] || cp .env.example .env

composer install
php artisan key:generate
php artisan octane:install --server=frankenphp

git config core.hooksPath .githooks
chmod +x .githooks/pre-commit

cat <<'EOF'

Setup complete. Start the server with:

  php artisan octane:start --server=frankenphp --workers=1 --port=8000

EOF
```

### 7.17 Scripts — `bin/smoke.sh`

A standalone script that fires **exactly one** request per row (so status checks never re-mutate) and
asserts body+status for all nine rows against a live URL; exits non-zero if any row fails.

```bash
#!/usr/bin/env bash
set -u
BASE="${1:-http://localhost:8000}"
JSON=(-H 'Content-Type: application/json' -H 'Accept: application/json')
pass=0; fail=0

check() { # check "label" "expected" "actual"
  if [ "$2" = "$3" ]; then echo "PASS  $1"; pass=$((pass+1));
  else echo "FAIL  $1 — expected [$2] got [$3]"; fail=$((fail+1)); fi
}

# Issue exactly ONE request and capture body + status together, so that
# checking the status never re-fires (and re-mutates) the request.
req() { # req [curl-args...]
  local out
  out="$(curl -s -w $'\n%{http_code}' "$@")"
  REPLY_CODE="${out##*$'\n'}"
  REPLY_BODY="${out%$'\n'*}"
}

echo "Smoke testing $BASE"

req -X POST "$BASE/reset"
check "1 reset status" 200 "$REPLY_CODE"
check "1 reset body"   OK  "$REPLY_BODY"

req "${JSON[@]}" "$BASE/balance?account_id=1234"
check "2 balance 1234 status" 404 "$REPLY_CODE"
check "2 balance 1234 body"   0   "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"deposit","destination":"100","amount":10}'
check "3 deposit status" 201 "$REPLY_CODE"
check "3 deposit body" '{"destination":{"id":"100","balance":10}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"deposit","destination":"100","amount":10}'
check "4 deposit status" 201 "$REPLY_CODE"
check "4 deposit body" '{"destination":{"id":"100","balance":20}}' "$REPLY_BODY"

req "${JSON[@]}" "$BASE/balance?account_id=100"
check "5 balance 100 status" 200 "$REPLY_CODE"
check "5 balance 100 body"   20  "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"withdraw","origin":"200","amount":10}'
check "6 withdraw 200 status" 404 "$REPLY_CODE"
check "6 withdraw 200 body"   0   "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"withdraw","origin":"100","amount":5}'
check "7 withdraw status" 201 "$REPLY_CODE"
check "7 withdraw body" '{"origin":{"id":"100","balance":15}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"transfer","origin":"100","amount":15,"destination":"300"}'
check "8 transfer status" 201 "$REPLY_CODE"
check "8 transfer body" '{"origin":{"id":"100","balance":0},"destination":{"id":"300","balance":15}}' "$REPLY_BODY"

req "${JSON[@]}" -X POST "$BASE/event" -d '{"type":"transfer","origin":"200","amount":15,"destination":"300"}'
check "9 transfer missing status" 404 "$REPLY_CODE"
check "9 transfer missing body"   0   "$REPLY_BODY"

echo "----"; echo "PASS=$pass FAIL=$fail"
[ "$fail" -eq 0 ]
```

### 7.18 Environment — `.env.example`

```dotenv
APP_NAME="Bank API"
APP_ENV=local
APP_KEY=
APP_DEBUG=false
APP_URL=http://localhost

APP_LOCALE=en
APP_FALLBACK_LOCALE=en

LOG_CHANNEL=stack
LOG_STACK=single
LOG_DEPRECATIONS_CHANNEL=null
LOG_LEVEL=debug

# Octane (FrankenPHP). A single resident worker keeps the in-memory Bank alive
# across requests — always run with --workers=1 (see README).
OCTANE_SERVER=frankenphp

# This API keeps all state in process memory: no database, cache, queue, mail,
# or sessions are provisioned. The drivers below are set to in-memory / no-op so
# a fresh clone runs without any external services.
DB_CONNECTION=sqlite
CACHE_STORE=array
QUEUE_CONNECTION=sync
SESSION_DRIVER=array
```

### 7.19 `composer.json` (relevant sections)

```jsonc
{
    "name": "augustomoraes/bank-api",
    "type": "project",
    "description": "In-memory Bank API built on Laravel and Octane (FrankenPHP).",
    "keywords": ["bank", "api", "octane", "frankenphp"],
    "license": "MIT",
    "require": {
        "php": "^8.5",
        "laravel/framework": "^13.8",
        "laravel/octane": "^2.17"
    },
    "require-dev": {
        "laravel/pail": "^1.2.5",
        "laravel/pint": "^1.27",
        "mockery/mockery": "^1.6",
        "nunomaduro/collision": "^8.6",
        "phpunit/phpunit": "^12.5.12"
    }
    // ...standard Laravel autoload + scripts...
}
```

`phpunit.xml` keeps the two suites and the in-memory testing env (sqlite `:memory:`, array cache,
sync queue, array session) — the standard Laravel scaffold values; no edits beyond what scaffolding
provides.

---

## 8. Concurrency & consistency note (for the README)

- **PHP has no preemptive concurrency for user code:** one process runs one request to completion. A
  `read → check → mutate` block is never interrupted mid-way.
- **`--workers=1` gives two guarantees:** (1) a *single shared* `Bank` (separate workers have separate
  memory — multi-worker would make balances diverge, a *consistency* bug); (2) strict serialization of
  requests → operations are **atomic by construction**, no locks.
- **No async I/O in handlers** → even under a coroutine driver there is no await point to interleave
  between check and mutate.
- **No mutex by design.** It would guard concurrency the runtime precludes. Scaling/durability would
  externalize the store (DB tx with `SELECT … FOR UPDATE`, or atomic Redis ops) — out of scope.

---

## 9. The gated commit sequence (build from commit 0)

**One spec = one commit. Every commit clears the gate (§6).** Conventional Commits; no "WIP". The
ordering obeys §6.3 (code before its tests; classes before the routes that reference them) so the
test suite is **green at every commit**.

| # | Commit message | What it adds | Gate stays green because |
|---|---|---|---|
| 0 | `chore: scaffold Laravel app + green-gate hook` | Fresh Laravel 13 app via `composer create-project`; add `.githooks/pre-commit`; `git config core.hooksPath .githooks`; trim `composer.json` to the deps in §7.19; `.env.example` (§7.18). | Scaffold is Pint-clean; default tests pass. Hook is active *before* the first `git commit`. |
| 1 | `feat(domain): account-not-found and insufficient-funds exceptions` | `AccountNotFoundException`, `InsufficientFundsException`. | New classes, no tests reference missing code. |
| 2 | `feat(domain): Account entity with credit/debit and no-overdraft invariant` | `Account` (without the positive-amount guard yet — see #10 for the order chosen historically; you may include the guard now and add `InvalidAmountException` in this commit). | Pure class; nothing breaks. |
| 3 | `feat(domain): Bank store with deposit/withdraw/transfer/balance/reset` | `Bank`. | Pure class. |
| 4 | `test(domain): unit cover all operations and error cases` | `tests/Unit/BankTest.php`. | All referenced domain code now exists → green. |
| 5 | `feat(http): bind Bank as a shared singleton` | `AppServiceProvider::register()` singleton + `bootstrap/providers.php`. | No routing change. |
| 6 | `feat(http): EventRequest validates type, amount and required fields` | `EventRequest`. | Class only. |
| 7 | `feat(http): thin BankController + IndexController` | both controllers. | Classes only; no routes yet. |
| 8 | `feat(http): root routes for reset, event, balance` | `routes/api.php`, empty `routes/web.php`, `apiPrefix: ''`, `health: '/up'` in `bootstrap/app.php`. | All controller classes already exist → routes resolve. |
| 9 | `feat(http): map domain exceptions to HTTP responses` | exception renderers in `bootstrap/app.php` (404/422 mappings + `shouldRenderJsonWhen`). | Pure config. |
| 10 | `feat(domain): enforce positive-amount invariant in the domain` | `Account::guardPositive()` + `InvalidAmountException` (if not folded into #2). | Domain change; covered by the amount-rejection unit tests. |
| 11 | `test(feature): 9 spec cases, full flow, GET no-side-effect, insufficient funds, invalid-amount mapping` | `tests/Feature/BankApiTest.php` (replaces the default example feature test). | Full HTTP stack exists → all rows pass. |
| 12 | `feat(runtime): Laravel Octane (FrankenPHP) single-worker for in-memory persistence` | `composer require laravel/octane`; `octane:install`; add `Bank::class` to `config/octane.php` `warm`; `OCTANE_SERVER=frankenphp`. | No test depends on Octane; suite still green. |
| 13 | `chore: remove unused Laravel scaffolding` | delete default example tests/controllers/migrations not used. | Removing dead code keeps green. |
| 14 | `chore(php): require PHP 8.5` | bump `"php": "^8.5"`. | No code change. |
| 15 | `docs: README + bin/smoke.sh + bin/setup.sh` | README (§11), smoke + setup scripts, ngrok notes. | Docs/scripts only. |
| 16 | `style: apply pint formatting` | `vendor/bin/pint`. | Pint gate now trivially green. |

> The historical repo split the positive-amount invariant into its own late commit (`feat(domain):
> enforce positive-amount invariant`) and a follow-up `fix(http): map InvalidAmountException to 422`.
> Either ordering is fine **as long as each commit clears the gate** — if you add a test for the
> domain guard, the guard must exist in the same or an earlier commit.

### Commit-0 procedure (the green-gate bootstrap)

```bash
composer create-project laravel/laravel bank-api    # scaffolds + installs vendor/
cd bank-api
git init
# author the gate before the first commit:
mkdir -p .githooks
$EDITOR .githooks/pre-commit        # contents from §6.2
chmod +x .githooks/pre-commit
git config core.hooksPath .githooks
# trim composer.json deps (§7.19), add .env.example (§7.18)
vendor/bin/pint                     # make the scaffold Pint-clean
git add -A
git commit -m "chore: scaffold Laravel app + green-gate hook"   # ← hook runs pint + tests, then allows
```

From here, every `git commit` re-runs the gate. A red suite or unformatted file **aborts the commit**.

---

## 10. Testing strategy (what the suites must prove)

**Unit (`tests/Unit/BankTest.php`) — pure PHPUnit, no app boot:**
deposit creates+sets balance; deposit accumulates; withdraw reduces; withdraw missing → throws;
withdraw insufficient → throws + balance unchanged; transfer moves funds (both sides correct);
transfer missing origin → throws + destination not created; transfer insufficient → origin unchanged +
destination not created; balanceOf missing → throws; reset clears; balanceOf has no side effect (call
twice, identical); deposit/withdraw/transfer reject non-positive amount and mutate nothing.

**Feature (`tests/Feature/BankApiTest.php`) — HTTP level:**
all 9 spec rows in one sequence (exact status + body, including bare `0` / bare `20`); GET balance has
no side effect (read twice, stable); insufficient funds → `422 {"error":"insufficient funds"}` with
state intact; malformed input → `422`; domain `InvalidAmountException` → `422 {"error":"invalid
amount"}` via a throwaway route that bypasses `EventRequest`.

Run: `php artisan test` (or `composer test`, which clears config first).

---

## 11. README contents (what to ship)

Keep it simple: run instructions + main decisions. Sections:
- One-line description + the contract table + the 9 rows (§2).
- **Requirements:** PHP 8.5+, Composer, ngrok (only for live grading). Octane fetches FrankenPHP.
- **Run locally:**
  ```bash
  composer install
  php artisan key:generate
  php artisan octane:install --server=frankenphp   # first run only
  php artisan octane:start  --server=frankenphp --workers=1 --port=8000
  ```
  with a prominent **"run with `--workers=1`"** warning and why.
- **Run tests:** `php artisan test`.
- **Expose publicly:** `ngrok http 8000`, then `bin/smoke.sh https://<sub>.ngrok-free.app` (expects
  `FAIL=0`).
- **Design decisions:** domain ⊥ HTTP; in-memory store via Octane single worker (and the `warm`
  detail); concurrency/atomicity (§8); why no Repository/DTO/Strategy; documented status codes.
- **Out of scope (one line each):** durability, authentication, horizontal scale — and how you'd add
  each.
- **Open questions for the reviewer:** insufficient-funds status (`422`); transfer-to-self (net-zero
  no-op); negative/zero amounts (rejected at validation).

---

## 12. Deployment (ngrok) for the live grading run

```bash
# 1. start the app — SINGLE worker so all requests share one in-memory Bank
php artisan octane:start --server=frankenphp --workers=1 --port=8000

# 2. second terminal: open the public tunnel
ngrok config add-authtoken <token>     # free signup reduces the interstitial
ngrok http 8000

# 3. pre-flight all 9 rows against the public URL before handing it over
bin/smoke.sh https://<your-subdomain>.ngrok-free.app   # expects PASS=… FAIL=0
```

⚠️ **ngrok free interstitial:** ngrok injects an HTML browser-warning page for *browser-like*
requests. Suites sending `Accept: application/json` bypass it. If the grader receives HTML instead of
JSON, that's the cause — use an authtoken; the JSON `Accept` path is normally unaffected.

---

## 13. Repo hygiene (must hold from commit 0)

- `.env` is **never committed** (only `.env.example`).
- Do not track: logs, compiled views, `octane-server-state.json`, `.phpunit.result.cache`,
  `vendor/`, `node_modules/`. The default Laravel `.gitignore` covers these — keep it.
- Conventional Commits; every commit clears the gate; no "WIP".

---

## 14. Quick-reference: invariants that must never regress

1. `app/Domain/**` imports **zero** `Illuminate\*` and references **zero** HTTP status codes.
2. **Validate before mutate** in every fallible operation; a failed op leaves state byte-identical.
3. Response shapes match §2 **exactly** (bare `OK`, bare numbers, exact JSON object keys/order).
4. Run with **`--workers=1`**; `Bank` is a singleton **and** listed in `config/octane.php` `warm`.
5. **No commit while red** — the §6 gate is the law; from commit 0 onward.
```

