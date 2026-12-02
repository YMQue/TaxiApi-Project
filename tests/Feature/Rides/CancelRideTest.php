<?php

namespace Tests\Feature\Rides;

use App\Enums\RideStatus;
use App\Jobs\SearchForDriver;
use App\Models\Ride;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Cancellation fee is 5.00 (seeded setting). */
class CancelRideTest extends TestCase
{
    private function riderCancels(Ride $ride, $rider, ?string $reason = null)
    {
        return $this->actingAsRider($rider)->postJson("/api/rider/rides/{$ride->id}/cancel", ['reason' => $reason]);
    }

    private function driverCancels(Ride $ride, $driver, ?string $reason = null)
    {
        return $this->actingAsDriver($driver)->postJson("/api/driver/rides/{$ride->id}/cancel", ['reason' => $reason]);
    }

    // ------------------------------------------------------------------ by the rider

    public function test_rider_cancels_while_still_searching_and_pays_nothing(): void
    {
        $rider = $this->makeRider(balance: 20);
        $ride  = $this->makeRide(['rider_id' => $rider->id]);

        $this->riderCancels($ride, $rider, 'changed my mind')
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_fee', 0);

        $ride->refresh();
        $this->assertSame('cancelled', $ride->status->value);
        $this->assertSame('rider', $ride->cancelled_by);
        $this->assertSame('changed my mind', $ride->cancel_reason);
        $this->assertNotNull($ride->cancelled_at);
        $this->assertSame(20.0, $this->riderBalance($rider));
    }

    public function test_rider_cancelling_after_acceptance_pays_the_driver_a_fee(): void
    {
        $rider  = $this->makeRider(balance: 20);
        $driver = $this->makeDriver(balance: 0);
        $ride   = $this->makeActiveRide($driver, 'accepted', ['rider_id' => $rider->id]);
        $before = $this->totalMoney();

        $this->riderCancels($ride, $rider)
            ->assertOk()
            ->assertJsonPath('data.cancellation_fee', 5);

        $this->assertSame('cancelled', $ride->fresh()->status->value);
        $this->assertSame(15.0, $this->riderBalance($rider));
        $this->assertSame(5.0, $this->driverBalance($driver));
        $this->assertSame($before, $this->totalMoney());
        $this->assertCount(1, $this->notificationsFor($driver->user, RideStatus::Cancelled->value));
    }

    public function test_the_fee_is_capped_at_what_the_rider_has(): void
    {
        $rider  = $this->makeRider(balance: 2);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'arrived', ['rider_id' => $rider->id]);

        $this->riderCancels($ride, $rider)->assertOk()->assertJsonPath('data.cancellation_fee', 2);

        $this->assertSame(0.0, $this->riderBalance($rider));
        $this->assertSame(2.0, $this->driverBalance($driver));
    }

    public function test_a_rider_with_an_empty_wallet_can_still_cancel_without_a_fee(): void
    {
        $rider  = $this->makeRider(balance: 0);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'accepted', ['rider_id' => $rider->id]);

        $this->riderCancels($ride, $rider)->assertOk()->assertJsonPath('data.cancellation_fee', 0);

        $this->assertSame('cancelled', $ride->fresh()->status->value);
        $this->assertSame(0.0, $this->driverBalance($driver));
    }

    public function test_rider_cannot_cancel_once_the_trip_started(): void
    {
        $rider  = $this->makeRider(balance: 20);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id]);

        $this->riderCancels($ride, $rider)->assertStatus(409);

        $this->assertSame('in_progress', $ride->fresh()->status->value);
        $this->assertSame(20.0, $this->riderBalance($rider));
    }

    public function test_cancelling_twice_charges_only_once(): void
    {
        $rider  = $this->makeRider(balance: 20);
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'accepted', ['rider_id' => $rider->id]);

        $this->riderCancels($ride, $rider)->assertOk();
        $this->riderCancels($ride, $rider)->assertStatus(409);

        $this->assertSame(15.0, $this->riderBalance($rider));
        $this->assertSame(5.0, $this->driverBalance($driver));
    }

    public function test_rider_cannot_cancel_someone_elses_ride(): void
    {
        $owner    = $this->makeRider();
        $stranger = $this->makeRider(balance: 20);
        $ride     = $this->makeRide(['rider_id' => $owner->id]);

        $this->riderCancels($ride, $stranger)->assertStatus(404);

        $this->assertSame('searching', $ride->fresh()->status->value);
        $this->assertSame(20.0, $this->riderBalance($stranger));
    }

    // ------------------------------------------------------------------ by the driver

    public function test_driver_cancelling_sends_the_ride_back_to_searching_without_him(): void
    {
        Queue::fake();
        $rider  = $this->makeRider();
        $driver = $this->makeDriver(balance: 20);
        $ride   = $this->makeActiveRide($driver, 'accepted', ['rider_id' => $rider->id]);

        $this->driverCancels($ride, $driver, 'car problem')->assertOk();

        $ride->refresh();
        $this->assertSame('searching', $ride->status->value, 'the ride must not die');
        $this->assertNull($ride->driver_id);
        $this->assertNull($ride->accepted_at);
        $this->assertSame([$driver->id], $ride->excluded_drivers);

        Queue::assertPushed(SearchForDriver::class, 1);
    }

    public function test_driver_cancelling_pays_a_fee_to_the_platform_and_tells_the_rider(): void
    {
        Queue::fake();
        $rider  = $this->makeRider();
        $driver = $this->makeDriver(balance: 20);
        $ride   = $this->makeActiveRide($driver, 'arrived', ['rider_id' => $rider->id]);

        $this->driverCancels($ride, $driver)->assertOk()->assertJsonPath('data.cancellation_fee', 5);

        $this->assertSame(15.0, $this->driverBalance($driver));
        $this->assertSame(5.0, $this->platformBalance());

        $notes = $this->notificationsFor($rider, RideStatus::Cancelled->value);
        $this->assertCount(1, $notes);
        $this->assertSame('searching', $notes->first()->data['status']);
    }

    public function test_a_driver_who_keeps_cancelling_is_remembered_once_per_ride(): void
    {
        Queue::fake();
        $driver = $this->makeDriver(balance: 20);
        $ride   = $this->makeActiveRide($driver, 'accepted', ['excluded_drivers' => [999]]);

        $this->driverCancels($ride, $driver)->assertOk();

        $this->assertEqualsCanonicalizing([999, $driver->id], $ride->fresh()->excluded_drivers);
    }

    public function test_driver_cannot_cancel_after_the_trip_started(): void
    {
        Queue::fake();
        $driver = $this->makeDriver(balance: 20);
        $ride   = $this->makeActiveRide($driver, 'in_progress');

        $this->driverCancels($ride, $driver)->assertStatus(409);

        $this->assertSame('in_progress', $ride->fresh()->status->value);
        $this->assertSame($driver->id, $ride->fresh()->driver_id);
        $this->assertSame(20.0, $this->driverBalance($driver));
        Queue::assertNothingPushed();
    }

    public function test_driver_cannot_cancel_someone_elses_ride(): void
    {
        Queue::fake();
        $owner    = $this->makeDriver();
        $stranger = $this->makeDriver(balance: 20);
        $ride     = $this->makeActiveRide($owner, 'accepted');

        $this->driverCancels($ride, $stranger)->assertStatus(404);

        $this->assertSame($owner->id, $ride->fresh()->driver_id);
        $this->assertSame(20.0, $this->driverBalance($stranger));
        Queue::assertNothingPushed();
    }

    public function test_the_second_cancel_by_the_same_driver_is_refused(): void
    {
        Queue::fake();
        $driver = $this->makeDriver(balance: 20);
        $ride   = $this->makeActiveRide($driver, 'accepted');

        $this->driverCancels($ride, $driver)->assertOk();
        $this->driverCancels($ride, $driver)->assertStatus(404);   // no longer his ride

        $this->assertSame(15.0, $this->driverBalance($driver), 'only one fee');
        Queue::assertPushed(SearchForDriver::class, 1);
    }
}
