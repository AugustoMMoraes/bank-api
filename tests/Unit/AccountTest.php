<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Account;
use App\Domain\Exceptions\InvalidAmountException;
use PHPUnit\Framework\TestCase;

final class AccountTest extends TestCase
{
    public function test_credit_up_to_int_max_is_allowed(): void
    {
        $account = new Account('100');

        $account->credit(PHP_INT_MAX);

        $this->assertSame(PHP_INT_MAX, $account->balance());
    }

    public function test_credit_that_would_overflow_is_rejected_and_leaves_balance_unchanged(): void
    {
        $account = new Account('100', PHP_INT_MAX);

        try {
            $account->credit(1);
            $this->fail('Expected InvalidAmountException for a credit that overflows the balance.');
        } catch (InvalidAmountException) {
            // expected — the guard rejects before mutating (BANK-5)
        }

        $this->assertSame(PHP_INT_MAX, $account->balance());
    }
}
