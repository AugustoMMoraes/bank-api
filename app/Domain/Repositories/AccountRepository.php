<?php

declare(strict_types=1);

namespace App\Domain\Repositories;

use App\Domain\Account;

/**
 * Persistence port for accounts. The domain depends on this interface only;
 * concrete stores (in-memory, database, …) live behind it in Infrastructure.
 */
interface AccountRepository
{
    /** Return the account, or null when it does not exist. No side effects. */
    public function find(string $id): ?Account;

    /** Insert or update the account, keyed by its id. */
    public function save(Account $account): void;

    /** Drop all accounts (used by POST /reset). */
    public function reset(): void;
}
