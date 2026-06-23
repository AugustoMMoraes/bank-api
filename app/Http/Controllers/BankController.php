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
            // Unreachable: EventRequest restricts `type` to these three. Fail closed (SEC-9)
            // and keep the dispatch total — validated() is array<string, mixed> to PHPStan L8.
            default => throw new \LogicException('Unexpected event type.'),
        };

        return response()->json($body, 201);
    }

    /** @return array{id: string, balance: int} */
    private function present(Account $account): array
    {
        return ['id' => $account->id(), 'balance' => $account->balance()];   // serialization in transport
    }

    /**
     * @param  array{origin: Account, destination: Account}  $pair
     * @return array{origin: array{id: string, balance: int}, destination: array{id: string, balance: int}}
     */
    private function presentPair(array $pair): array
    {
        return [
            'origin' => $this->present($pair['origin']),
            'destination' => $this->present($pair['destination']),
        ];
    }
}
