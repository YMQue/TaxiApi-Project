<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class AccessControlTest extends TestCase
{
    public function test_every_protected_area_needs_a_login(): void
    {
        $this->getJson('/api/rider/rides')->assertStatus(401);
        $this->postJson('/api/rider/rides/request', [])->assertStatus(401);
        $this->getJson('/api/rider/wallet')->assertStatus(401);
        $this->getJson('/api/driver/status')->assertStatus(401);
        $this->postJson('/api/driver/wallet/withdraw', [])->assertStatus(401);
        $this->getJson('/api/admin/wallet/withdrawl-requests')->assertStatus(401);
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_a_driver_cannot_use_rider_endpoints(): void
    {
        $driver = $this->makeDriver();

        $this->actingAsDriver($driver);
        $this->getJson('/api/rider/rides')->assertStatus(403);
        $this->getJson('/api/rider/wallet')->assertStatus(403);
        $this->postJson('/api/rider/rides/request', [])->assertStatus(403);
    }

    public function test_a_rider_cannot_use_driver_endpoints(): void
    {
        $rider = $this->makeRider(balance: 500);

        $this->actingAsRider($rider);
        $this->getJson('/api/driver/status')->assertStatus(403);
        $this->postJson('/api/driver/wallet/withdraw', ['amount' => 100, 'bank_name' => 'x', 'account_number' => '1', 'iban' => 'x'])
            ->assertStatus(403);
        $this->postJson('/api/driver/rides/1/accept')->assertStatus(403);
    }

    public function test_riders_and_drivers_cannot_reach_admin_endpoints(): void
    {
        $this->actingAsRider($this->makeRider());
        $this->getJson('/api/admin/wallet/withdrawl-requests')->assertStatus(401);
        $this->postJson('/api/admin/wallet/manual-adjust', [])->assertStatus(401);

        $this->actingAsDriver($this->makeDriver());
        $this->postJson('/api/admin/wallet/withdrawl-requests/1/approve')->assertStatus(401);
    }

    public function test_admin_permissions_are_enforced_per_area(): void
    {
        $support = $this->makeAdmin(['view_riders'], 'support');

        $this->actingAsAdmin($support);
        $this->getJson('/api/admin/riders')->assertOk();
        $this->getJson('/api/admin/wallet/withdrawl-requests')->assertStatus(403);
        $this->getJson('/api/admin/wallet/topup-requests')->assertStatus(403);
        $this->postJson('/api/admin/wallet/manual-adjust', [])->assertStatus(403);
        $this->getJson('/api/admin/admins')->assertStatus(403);
    }

    public function test_admin_login_issues_a_token_only_for_valid_credentials(): void
    {
        $this->postJson('/api/admin/login', ['email' => 'admin@example.com', 'password' => 'password'])
            ->assertSuccessful();

        $this->postJson('/api/admin/login', ['email' => 'admin@example.com', 'password' => 'wrong'])
            ->assertStatus(422);
    }
}
