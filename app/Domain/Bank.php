<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Exceptions\AccountNotFoundException;
use App\Domain\Exceptions\SelfTransferException;
use App\Domain\Repositories\AccountRepository;

final class Bank
{
    public function __construct(
        private readonly AccountRepository $accounts,
    ) {}

    public function reset(): void
    {
        $this->accounts->reset();
    }

    public function balanceOf(string $id): int
    {
        return $this->mustFind($id)->balance();   // read-only: no side effect
    }

    public function deposit(string $destination, int $amount): Account
    {
        $account = $this->accounts->find($destination) ?? new Account($destination);
        $account->credit($amount);                 // throws before we persist a new account
        $this->accounts->save($account);

        return $account;
    }

    public function withdraw(string $origin, int $amount): Account
    {
        $account = $this->mustFind($origin);       // 404 if missing
        $account->debit($amount);                  // 402 if insufficient; balance untouched on throw
        $this->accounts->save($account);

        return $account;
    }

    /** @return array{origin: Account, destination: Account} */
    public function transfer(string $origin, string $destination, int $amount): array
    {
        if ($origin === $destination) {
            throw new SelfTransferException($origin);   // structural: reject before any mutation (BANK-3)
        }

        $from = $this->mustFind($origin);          // 404 if missing — BEFORE any mutation
        $from->debit($amount);                     // funds checked first; throw leaves state intact
        $to = $this->accounts->find($destination) ?? new Account($destination);
        $to->credit($amount);

        $this->accounts->save($from);
        $this->accounts->save($to);

        return ['origin' => $from, 'destination' => $to];
    }

    private function mustFind(string $id): Account
    {
        return $this->accounts->find($id) ?? throw new AccountNotFoundException($id);
    }
}
