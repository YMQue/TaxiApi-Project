<?php

namespace Tests\Feature\Rides;

use App\Models\PromoCode;
use App\Models\PromoCodeUsage;
use App\Models\Ride;
use Tests\TestCase;

/**
 * Fare 50, commission 20%  =>  platform commission 10, driver earning 40.
 */
class CompleteRidePaymentTest extends TestCase
{
    private function complete(Ride $ride, $driver)
    {
        return $this->actingAsDriver($driver)->postJson("/api/driver/rides/{$ride->id}/completed");
    }

    public function test_cash_ride_driver_owes_the_commission_to_the_platform(): void
    {
        $rider  = $this->makeRider(balance: 30);
        $driver = $this->makeDriver(balance: 0);
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id, 'payment_method' => 'cash']);

        $this->complete($ride, $driver)->assertOk();

        $ride->refresh();
        $this->assertSame('cash', $ride->payment_method);
        $this->assertFalse($ride->payment_fallback);
        $this->assertEquals(50.00, (float) $ride->final_fare);
        $this->assertEquals(10.00, (float) $ride->commission_amount);
        $this->assertEquals(40.00, (float) $ride->driver_earning);

        $this->assertSame(30.0, $this->riderBalance($rider), 'rider wallet untouched on cash');
        $this->assertSame(-10.0, $this->driverBalance($driver), 'driver holds the cash, so owes the commission');
        $this->assertSame(10.0, $this->platformBalance());
    }

    public function test_wallet_ride_moves_the_money_and_nothing_is_lost(): void
    {
        $rider  = $this->makeRider(balance: 100);
        $driver = $this->makeDriver(balance: 0);
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id, 'payment_method' => 'wallet']);
        $before = $this->totalMoney();

        $this->complete($ride, $driver)->assertOk();

        $this->assertSame('wallet', $ride->fresh()->payment_method);
        $this->assertSame(50.0, $this->riderBalance($rider));
        $this->assertSame(40.0, $this->driverBalance($driver));
        $this->assertSame(10.0, $this->platformBalance());
        $this->assertSame($before, $this->totalMoney());
    }

    public function test_wallet_ride_with_exactly_enough_balance_still_uses_the_wallet(): void
    {
        $rider  = $this->makeRider(balance: 50);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id, 'payment_method' => 'wallet']);

        $this->complete($ride, $driver)->assertOk();

        $this->assertSame('wallet', $ride->fresh()->payment_method);
        $this->assertSame(0.0, $this->riderBalance($rider));
    }

    public function test_when_the_balance_dropped_the_ride_still_completes_in_cash(): void
    {
        $rider  = $this->makeRider(balance: 20);   // was enough at request time, not any more
        $driver = $this->makeDriver(balance: 0);
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id, 'payment_method' => 'wallet']);

        $this->complete($ride, $driver)
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_method', 'cash');

        $ride->refresh();
        $this->assertSame('completed', $ride->status->value);
        $this->assertSame('cash', $ride->payment_method);
        $this->assertTrue($ride->payment_fallback);

        $this->assertSame(20.0, $this->riderBalance($rider), 'the rider wallet must not be touched');
        $this->assertSame(-10.0, $this->driverBalance($driver));
        $this->assertSame(10.0, $this->platformBalance());

        $this->assertCount(1, $this->notificationsFor($rider, 'payment'), 'rider must be told to pay cash');
        $this->assertCount(1, $this->notificationsFor($driver->user, 'payment'), 'driver must be told to collect cash');
    }

    public function test_completing_twice_does_not_charge_twice(): void
    {
        $rider  = $this->makeRider(balance: 100);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id, 'payment_method' => 'wallet']);

        $this->complete($ride, $driver)->assertOk();
        $this->complete($ride, $driver)->assertStatus(404);

        $this->assertSame(50.0, $this->riderBalance($rider));
        $this->assertSame(40.0, $this->driverBalance($driver));
        $this->assertSame(10.0, $this->platformBalance());
    }

    public function test_a_ride_that_is_not_in_progress_cannot_be_completed(): void
    {
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'arrived');

        $this->complete($ride, $driver)->assertStatus(404);
        $this->assertSame('arrived', $ride->fresh()->status->value);
    }

    // ------------------------------------------------------------------ promo

    public function test_promo_equal_to_the_commission_leaves_the_platform_at_zero(): void
    {
        $promo  = PromoCode::create(['code' => 'TEN', 'type' => 'fixed', 'value' => 10, 'is_active' => true]);
        $rider  = $this->makeRider(balance: 100);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', [
            'rider_id' => $rider->id, 'payment_method' => 'wallet', 'promo_code_id' => $promo->id,
        ]);
        $before = $this->totalMoney();

        $this->complete($ride, $driver)->assertOk();

        $this->assertEquals(40.00, (float) $ride->fresh()->final_fare, 'rider pays fare minus discount');
        $this->assertSame(60.0, $this->riderBalance($rider));
        $this->assertSame(40.0, $this->driverBalance($driver), 'driver earning is unaffected by the promo');
        $this->assertSame(0.0, $this->platformBalance());
        $this->assertSame($before, $this->totalMoney());

        $this->assertEquals(10.00, (float) PromoCodeUsage::where('ride_id', $ride->id)->value('discount_amount'));
        $this->assertSame(1, $promo->fresh()->used_count);
    }

    public function test_promo_bigger_than_the_commission_is_paid_by_the_platform_on_wallet_rides(): void
    {
        $promo  = PromoCode::create(['code' => 'TWENTY', 'type' => 'fixed', 'value' => 20, 'is_active' => true]);
        $rider  = $this->makeRider(balance: 100);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', [
            'rider_id' => $rider->id, 'payment_method' => 'wallet', 'promo_code_id' => $promo->id,
        ]);
        $before = $this->totalMoney();

        $this->complete($ride, $driver)->assertOk();

        $this->assertSame(70.0, $this->riderBalance($rider));   // pays 30
        $this->assertSame(40.0, $this->driverBalance($driver));
        $this->assertSame(-10.0, $this->platformBalance());      // 10 commission - 20 promo
        $this->assertSame($before, $this->totalMoney());
    }

    public function test_promo_bigger_than_the_commission_is_compensated_to_the_driver_on_cash_rides(): void
    {
        $promo  = PromoCode::create(['code' => 'TWENTY', 'type' => 'fixed', 'value' => 20, 'is_active' => true]);
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', [
            'rider_id' => $rider->id, 'payment_method' => 'cash', 'promo_code_id' => $promo->id,
        ]);

        $this->complete($ride, $driver)->assertOk();

        // driver collected 30 in cash but earned 40: the platform owes him 10
        $this->assertSame(10.0, $this->driverBalance($driver));
        $this->assertSame(-10.0, $this->platformBalance());
    }

    public function test_an_exhausted_promo_is_ignored_and_the_rider_pays_full_price(): void
    {
        $promo = PromoCode::create(['code' => 'ONCE', 'type' => 'fixed', 'value' => 10, 'is_active' => true, 'usage_limit' => 1]);
        $promo->forceFill(['used_count' => 1])->save();

        $rider  = $this->makeRider(balance: 100);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', [
            'rider_id' => $rider->id, 'payment_method' => 'wallet', 'promo_code_id' => $promo->id,
        ]);

        $this->complete($ride, $driver)->assertOk();

        $this->assertEquals(50.00, (float) $ride->fresh()->final_fare);
        $this->assertSame(50.0, $this->riderBalance($rider));
        $this->assertSame(1, $promo->fresh()->used_count);
    }
}
