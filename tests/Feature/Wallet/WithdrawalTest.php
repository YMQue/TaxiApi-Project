<?php

namespace Tests\Feature\Wallet;

use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use Tests\TestCase;

/** min_withdrawal_amount is 50 (seeded setting). */
class WithdrawalTest extends TestCase
{
    private function payload(float $amount = 100): array
    {
        return ['amount' => $amount, 'bank_name' => 'Al Rajhi', 'account_number' => '123456', 'iban' => 'SA0380000000608010167519'];
    }

    private function withdraw($driver, float $amount = 100)
    {
        return $this->actingAsDriver($driver)->postJson('/api/driver/wallet/withdraw', $this->payload($amount));
    }

    private function cancelWithdrawal($driver, WithdrawalRequest $request)
    {
        return $this->actingAsDriver($driver)->postJson("/api/driver/wallet/cancel-withdrawal/{$request->id}");
    }

    private function approve(WithdrawalRequest $request)
    {
        return $this->actingAsAdmin($this->makeAdmin())
            ->postJson("/api/admin/wallet/withdrawl-requests/{$request->id}/approve", ['admin_note' => 'paid']);
    }

    private function reject(WithdrawalRequest $request, string $note = 'wrong IBAN')
    {
        return $this->actingAsAdmin($this->makeAdmin())
            ->postJson("/api/admin/wallet/withdrawl-requests/{$request->id}/reject", ['admin_note' => $note]);
    }

    // ------------------------------------------------------------------ requesting

    public function test_requesting_a_withdrawal_holds_the_money_immediately(): void
    {
        $driver = $this->makeDriver(balance: 300);

        $id = $this->withdraw($driver, 100)->assertCreated()->json('data.id');

        $request = WithdrawalRequest::findOrFail($id);
        $this->assertSame('pending', $request->status);
        $this->assertSame($driver->id, $request->driver_id);
        $this->assertSame(200.0, $this->driverBalance($driver), 'the amount must leave the available balance right away');

        $hold = WalletTransaction::where('category', 'withdrawal_hold')->first();
        $this->assertNotNull($hold);
        $this->assertSame('debit', $hold->type);
        $this->assertEquals(100.00, (float) $hold->amount);
        $this->assertSame($request->id, $hold->reference_id);
    }

    public function test_the_driver_cannot_spend_money_that_is_waiting_for_approval(): void
    {
        $driver = $this->makeDriver(balance: 100);
        $this->withdraw($driver, 100)->assertCreated();

        // a second request can't be opened (one pending at a time) and the balance is already gone
        $this->withdraw($driver, 50)->assertStatus(409);
        $this->assertSame(0.0, $this->driverBalance($driver));
    }

    public function test_withdrawing_more_than_the_balance_is_refused_and_leaves_no_trace(): void
    {
        $driver = $this->makeDriver(balance: 60);

        $this->withdraw($driver, 100)->assertStatus(422);

        $this->assertSame(0, WithdrawalRequest::count());
        $this->assertSame(60.0, $this->driverBalance($driver));
        $this->assertSame(0, WalletTransaction::where('category', 'withdrawal_hold')->count());
    }

    public function test_a_negative_balance_cannot_withdraw_anything(): void
    {
        $driver = $this->makeDriver(balance: -10);   // owes commission from cash rides

        $this->withdraw($driver, 50)->assertStatus(422);
        $this->assertSame(0, WithdrawalRequest::count());
    }

    public function test_the_minimum_amount_is_enforced(): void
    {
        $driver = $this->makeDriver(balance: 500);

        $this->withdraw($driver, 10)->assertStatus(422);
        $this->assertSame(500.0, $this->driverBalance($driver));
    }

    public function test_withdraw_status_returns_the_latest_request(): void
    {
        $driver = $this->makeDriver(balance: 300);
        $first  = $this->withdraw($driver, 60)->json('data.id');
        $this->cancelWithdrawal($driver, WithdrawalRequest::findOrFail($first))->assertOk();
        $second = $this->withdraw($driver, 70)->json('data.id');

        $this->actingAsDriver($driver)
            ->getJson('/api/driver/wallet/withdraw-status')
            ->assertOk()
            ->assertJsonPath('data.id', $second)
            ->assertJsonPath('data.status', 'pending');
    }

    // ------------------------------------------------------------------ driver cancels

    public function test_cancelling_a_pending_request_gives_the_money_back(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->cancelWithdrawal($driver, $request)->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame(300.0, $this->driverBalance($driver));
        $this->assertSame(1, WalletTransaction::where('category', 'withdrawal_refund')->count());
    }

    public function test_cancelling_twice_refunds_only_once(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->cancelWithdrawal($driver, $request)->assertOk();
        $this->cancelWithdrawal($driver, $request)->assertStatus(409);

        $this->assertSame(300.0, $this->driverBalance($driver));
        $this->assertSame(1, WalletTransaction::where('category', 'withdrawal_refund')->count());
    }

    public function test_a_driver_can_open_a_new_request_after_cancelling(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $this->cancelWithdrawal($driver, $request)->assertOk();

        $this->withdraw($driver, 120)->assertCreated();
        $this->assertSame(180.0, $this->driverBalance($driver));
    }

    public function test_a_driver_cannot_cancel_someone_elses_request(): void
    {
        $owner    = $this->makeDriver(balance: 300);
        $stranger = $this->makeDriver(balance: 0);
        $request  = WithdrawalRequest::findOrFail($this->withdraw($owner, 100)->json('data.id'));

        $this->cancelWithdrawal($stranger, $request)->assertStatus(404);

        $this->assertSame('pending', $request->fresh()->status);
        $this->assertSame(0.0, $this->driverBalance($stranger));
    }

    public function test_an_approved_request_can_no_longer_be_cancelled(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $this->approve($request)->assertOk();

        $this->cancelWithdrawal($driver, $request)->assertStatus(409);
        $this->assertSame(200.0, $this->driverBalance($driver), 'money was paid out, no refund');
    }

    // ------------------------------------------------------------------ admin decides

    public function test_approval_does_not_move_money_again(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->approve($request)->assertOk()->assertJsonPath('data.status', 'approved');

        $request->refresh();
        $this->assertSame('approved', $request->status);
        $this->assertNotNull($request->processed_at);
        $this->assertSame(200.0, $this->driverBalance($driver));
        $this->assertCount(1, $this->notificationsFor($driver->user, 'payment'));
    }

    public function test_rejection_refunds_the_driver_and_keeps_the_note(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->reject($request, 'wrong IBAN')->assertOk()->assertJsonPath('data.status', 'rejected');

        $request->refresh();
        $this->assertSame('rejected', $request->status);
        $this->assertSame('wrong IBAN', $request->admin_note);
        $this->assertSame(300.0, $this->driverBalance($driver));
    }

    public function test_rejecting_twice_refunds_only_once(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->reject($request)->assertOk();
        $this->reject($request)->assertStatus(409);

        $this->assertSame(300.0, $this->driverBalance($driver), 'a double click must not print money');
        $this->assertSame(1, WalletTransaction::where('category', 'withdrawal_refund')->count());
    }

    public function test_a_processed_request_cannot_be_flipped_by_the_admin(): void
    {
        $driver   = $this->makeDriver(balance: 600);
        $approved = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $this->approve($approved)->assertOk();
        $this->reject($approved)->assertStatus(409);

        $rejected = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $this->reject($rejected)->assertOk();
        $this->approve($rejected)->assertStatus(409);

        // 600 - 100 (approved, paid out) - 100 + 100 (rejected, refunded) = 500
        $this->assertSame(500.0, $this->driverBalance($driver));
    }

    public function test_cancel_then_admin_reject_cannot_refund_a_second_time(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));

        $this->cancelWithdrawal($driver, $request)->assertOk();
        $this->reject($request)->assertStatus(409);

        $this->assertSame(300.0, $this->driverBalance($driver));
    }

    public function test_an_admin_without_the_permission_is_refused(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $support = $this->makeAdmin(['view_riders'], 'support');

        $this->actingAsAdmin($support)
            ->postJson("/api/admin/wallet/withdrawl-requests/{$request->id}/approve")
            ->assertStatus(403);

        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_a_support_admin_with_the_permission_can_decide(): void
    {
        $driver  = $this->makeDriver(balance: 300);
        $request = WithdrawalRequest::findOrFail($this->withdraw($driver, 100)->json('data.id'));
        $support = $this->makeAdmin(['manage_withdrawals'], 'support');

        $this->actingAsAdmin($support)
            ->postJson("/api/admin/wallet/withdrawl-requests/{$request->id}/approve", ['admin_note' => 'ok'])
            ->assertOk();
    }

    public function test_admin_lists_withdrawals_with_the_driver_name(): void
    {
        $driver = $this->makeDriver(balance: 300);
        $this->withdraw($driver, 100)->assertCreated();

        $this->actingAsAdmin($this->makeAdmin())
            ->getJson('/api/admin/wallet/withdrawl-requests?status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.driver.id', $driver->id);
    }
}
