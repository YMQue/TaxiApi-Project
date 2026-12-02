<?php

namespace Tests\Feature\Wallet;

use App\Models\TopupRequest;
use App\Models\WalletTransaction;
use Tests\TestCase;

class TopupAndWalletTest extends TestCase
{
    private function requestTopup($rider, float $amount = 100, string $ref = 'PAY-1')
    {
        return $this->actingAsRider($rider)
            ->postJson('/api/rider/wallet/topup', ['amount' => $amount, 'payment_ref' => $ref]);
    }

    private function admin()
    {
        return $this->actingAsAdmin($this->makeAdmin());
    }

    public function test_a_topup_request_waits_for_the_admin_and_gives_no_money_yet(): void
    {
        $rider = $this->makeRider();

        $this->requestTopup($rider)->assertCreated()->assertJsonPath('data.status', 'pending');

        $this->assertSame(0.0, $this->riderBalance($rider));
    }

    public function test_the_same_payment_reference_cannot_be_used_twice(): void
    {
        $rider = $this->makeRider();

        $this->requestTopup($rider, 100, 'PAY-1')->assertCreated();
        $this->requestTopup($rider, 100, 'PAY-1')->assertStatus(422);
    }

    public function test_approval_credits_the_wallet_exactly_once(): void
    {
        $rider = $this->makeRider();
        $id    = $this->requestTopup($rider, 100)->json('data.id');

        $this->admin()->postJson("/api/admin/wallet/topup-requests/{$id}/approve")->assertOk();
        $this->admin()->postJson("/api/admin/wallet/topup-requests/{$id}/approve")->assertStatus(409);

        $this->assertSame(100.0, $this->riderBalance($rider));
        $this->assertSame(1, WalletTransaction::where('type', 'credit')->count());
        $this->assertCount(1, $this->notificationsFor($rider, 'payment'));
    }

    public function test_rejection_gives_no_money_and_cannot_be_approved_afterwards(): void
    {
        $rider = $this->makeRider();
        $id    = $this->requestTopup($rider, 100)->json('data.id');

        $this->admin()->postJson("/api/admin/wallet/topup-requests/{$id}/reject", ['admin_note' => 'no payment found'])->assertOk();
        $this->admin()->postJson("/api/admin/wallet/topup-requests/{$id}/approve")->assertStatus(409);

        $this->assertSame(0.0, $this->riderBalance($rider));
        $this->assertSame('rejected', TopupRequest::findOrFail($id)->status);
    }

    public function test_wallet_balance_and_history_endpoints(): void
    {
        $rider = $this->makeRider(balance: 75);
        $id    = $this->requestTopup($rider, 25)->json('data.id');
        $this->admin()->postJson("/api/admin/wallet/topup-requests/{$id}/approve")->assertOk();

        $this->actingAsRider($rider)->getJson('/api/rider/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', '100.00');

        $this->getJson('/api/rider/wallet/transactions')->assertOk();
    }

    public function test_a_drivers_wallet_is_separate_from_the_riders_wallet(): void
    {
        $driver = $this->makeDriver(balance: 40);

        $this->actingAsDriver($driver)->getJson('/api/driver/wallet')
            ->assertOk()
            ->assertJsonPath('data.balance', '40.00');
    }
}
