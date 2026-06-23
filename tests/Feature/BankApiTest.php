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

    public function test_withdraw_with_insufficient_funds_returns_402(): void
    {
        $this->post('/reset');
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 5]);

        $this->postJson('/event', ['type' => 'withdraw', 'origin' => '100', 'amount' => 10])
            ->assertStatus(402)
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
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => -5])
            ->assertStatus(422);                                   // negative amount (BANK-2)
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 10.5])
            ->assertStatus(422);                                   // non-integer amount (BANK-2)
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

    public function test_self_transfer_is_rejected_at_the_edge_422(): void
    {
        $this->post('/reset');
        $this->postJson('/event', ['type' => 'deposit', 'destination' => '100', 'amount' => 10]);

        $this->postJson('/event', ['type' => 'transfer', 'origin' => '100', 'destination' => '100', 'amount' => 5])
            ->assertStatus(422);

        // state must be intact after the rejected transfer
        $r = $this->getJson('/balance?account_id=100');
        $this->assertSame('10', $r->getContent());
    }

    public function test_self_transfer_from_domain_is_mapped_to_422(): void
    {
        Route::post('/_test/raw-self-transfer', fn (Bank $bank) => response()->json(
            $bank->transfer('100', '100', 5)
        ));

        $this->postJson('/_test/raw-self-transfer')
            ->assertStatus(422)
            ->assertExactJson(['error' => 'self transfer']);
    }
}
