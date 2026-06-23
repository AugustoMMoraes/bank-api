<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Bank;
use App\Domain\Exceptions\AccountNotFoundException;
use App\Domain\Exceptions\InsufficientFundsException;
use App\Domain\Exceptions\InvalidAmountException;
use App\Domain\Exceptions\SelfTransferException;
use App\Infrastructure\Persistence\InMemoryAccountRepository;
use PHPUnit\Framework\TestCase;

final class BankTest extends TestCase
{
    public function test_deposit_creates_account_and_sets_balance(): void
    {
        $bank = $this->makeBank();
        $account = $bank->deposit('100', 10);

        $this->assertSame('100', $account->id());
        $this->assertSame(10, $account->balance());
        $this->assertSame(10, $bank->balanceOf('100'));
    }

    public function test_deposit_into_existing_account_accumulates(): void
    {
        $bank = $this->makeBank();
        $bank->deposit('100', 10);
        $bank->deposit('100', 10);

        $this->assertSame(20, $bank->balanceOf('100'));
    }

    public function test_withdraw_reduces_balance(): void
    {
        $bank = $this->makeBank();
        $bank->deposit('100', 20);
        $account = $bank->withdraw('100', 5);

        $this->assertSame(15, $account->balance());
        $this->assertSame(15, $bank->balanceOf('100'));
    }

    public function test_withdraw_from_missing_account_throws(): void
    {
        $bank = $this->makeBank();

        $this->expectException(AccountNotFoundException::class);
        $bank->withdraw('200', 10);
    }

    public function test_withdraw_with_insufficient_funds_throws_and_keeps_balance(): void
    {
        $bank = $this->makeBank();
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
        $bank = $this->makeBank();
        $bank->deposit('100', 15);
        $result = $bank->transfer('100', '300', 15);

        $this->assertSame(0, $result['origin']->balance());
        $this->assertSame(15, $result['destination']->balance());
        $this->assertSame(0, $bank->balanceOf('100'));
        $this->assertSame(15, $bank->balanceOf('300'));
    }

    public function test_transfer_from_missing_origin_throws_and_mutates_nothing(): void
    {
        $bank = $this->makeBank();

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
        $bank = $this->makeBank();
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

    public function test_transfer_to_same_account_throws_and_mutates_nothing(): void
    {
        $bank = $this->makeBank();
        $bank->deposit('100', 10);

        try {
            $bank->transfer('100', '100', 5);
            $this->fail('expected SelfTransferException');
        } catch (SelfTransferException) {
            $this->assertSame(10, $bank->balanceOf('100'));   // balance untouched
        }
    }

    public function test_balance_of_missing_account_throws(): void
    {
        $bank = $this->makeBank();

        $this->expectException(AccountNotFoundException::class);
        $bank->balanceOf('1234');
    }

    public function test_reset_clears_all_state(): void
    {
        $bank = $this->makeBank();
        $bank->deposit('100', 10);
        $bank->reset();

        $this->expectException(AccountNotFoundException::class);
        $bank->balanceOf('100');
    }

    public function test_balance_of_has_no_side_effect(): void
    {
        $bank = $this->makeBank();
        $bank->deposit('100', 10);

        $first = $bank->balanceOf('100');
        $second = $bank->balanceOf('100');

        $this->assertSame(10, $first);
        $this->assertSame($first, $second);   // reads are stable / non-mutating
    }

    public function test_deposit_rejects_non_positive_amount(): void
    {
        $bank = $this->makeBank();

        $this->expectException(InvalidAmountException::class);
        $bank->deposit('100', 0);
    }

    public function test_rejected_deposit_creates_no_account(): void
    {
        $bank = $this->makeBank();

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
        $bank = $this->makeBank();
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
        $bank = $this->makeBank();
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

    private function makeBank(): Bank
    {
        return new Bank(new InMemoryAccountRepository);
    }
}
