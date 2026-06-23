<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Account;
use App\Infrastructure\Persistence\InMemoryAccountRepository;
use PHPUnit\Framework\TestCase;

final class InMemoryAccountRepositoryTest extends TestCase
{
    public function test_find_returns_null_for_unknown_account(): void
    {
        $repo = new InMemoryAccountRepository;

        $this->assertNull($repo->find('nope'));
    }

    public function test_save_then_find_round_trips_the_same_account(): void
    {
        $repo = new InMemoryAccountRepository;
        $account = new Account('100', 10);

        $repo->save($account);

        $this->assertSame($account, $repo->find('100'));
        $this->assertSame(10, $repo->find('100')->balance());
    }

    public function test_reset_clears_all_accounts(): void
    {
        $repo = new InMemoryAccountRepository;
        $repo->save(new Account('100', 10));

        $repo->reset();

        $this->assertNull($repo->find('100'));
    }
}
