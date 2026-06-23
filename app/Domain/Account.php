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
        $this->guardNoOverflow($amount);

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

    private function guardNoOverflow(int $amount): void
    {
        // A credit must never silently wrap the balance past PHP_INT_MAX (BANK-5):
        // reject before mutating so the balance is always trustworthy.
        if ($amount > PHP_INT_MAX - $this->balance) {
            throw new InvalidAmountException($amount);
        }
    }
}
