<?php

namespace Tests\Feature\Rides;

use App\Enums\RideStatus;
use App\Jobs\SearchForDriver;
use App\Models\ride_status_log;
use App\Models\Ride;
use App\Services\Rides\RideOfferService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DriverRideFlowTest extends TestCase
{
    private function url(Ride $ride, string $action): string
    {
        return "/api/driver/rides/{$ride->id}/{$action}";
    }

    // ------------------------------------------------------------------ accept

    public function test_the_offered_driver_can_accept_the_ride(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeRide(['rider_id' => $rider->id]);
        $this->offerRideTo($ride, $driver);

        $this->actingAsDriver($driver)
            ->postJson($this->url($ride, 'accept'))
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.driver_id', $driver->id);

        $ride->refresh();
        $this->assertSame('accepted', $ride->status->value);
        $this->assertSame($driver->id, $ride->driver_id);
        $this->assertNotNull($ride->accepted_at);

        $this->assertTrue(ride_status_log::where('ride_id', $ride->id)->where('status', 'accepted')->exists());
        $this->assertCount(1, $this->notificationsFor($rider, RideStatus::Accepted->value));
        $this->assertNull(Cache::get("ride:{$ride->id}:offered_driver"), 'the offer must be consumed');
    }

    public function test_a_driver_who_was_not_offered_the_ride_cannot_accept_it(): void
    {
        $offered = $this->makeDriver();
        $other   = $this->makeDriver();
        $ride    = $this->makeRide();
        $this->offerRideTo($ride, $offered);

        $this->actingAsDriver($other)->postJson($this->url($ride, 'accept'))->assertStatus(403);

        $this->assertSame('searching', $ride->fresh()->status->value);
        $this->assertNull($ride->fresh()->driver_id);
    }

    public function test_only_one_driver_wins_when_two_try_to_accept(): void
    {
        $first  = $this->makeDriver();
        $second = $this->makeDriver();
        $ride   = $this->makeRide();
        $this->offerRideTo($ride, $first);

        $this->actingAsDriver($first)->postJson($this->url($ride, 'accept'))->assertOk();
        $this->actingAsDriver($second)->postJson($this->url($ride, 'accept'))->assertStatus(404);

        $this->assertSame($first->id, $ride->fresh()->driver_id);
    }

    public function test_accepting_the_same_ride_twice_does_not_change_anything(): void
    {
        $driver = $this->makeDriver();
        $ride   = $this->makeRide();
        $this->offerRideTo($ride, $driver);
        $this->actingAsDriver($driver);

        $this->postJson($this->url($ride, 'accept'))->assertOk();
        $this->postJson($this->url($ride, 'accept'))->assertStatus(404);

        $this->assertSame(1, ride_status_log::where('ride_id', $ride->id)->where('status', 'accepted')->count());
    }

    public function test_a_driver_with_an_active_ride_cannot_accept_another(): void
    {
        $driver = $this->makeDriver();
        $this->makeActiveRide($driver, 'in_progress');

        $ride = $this->makeRide();
        $this->offerRideTo($ride, $driver);

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'accept'))->assertStatus(409);
        $this->assertSame('searching', $ride->fresh()->status->value);
    }

    // ------------------------------------------------------------------ reject

    public function test_rejecting_excludes_the_driver_and_restarts_the_search(): void
    {
        Queue::fake();
        $driver = $this->makeDriver();
        $ride   = $this->makeRide();
        $this->offerRideTo($ride, $driver);

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'reject'))->assertOk();

        $this->assertContains($driver->id, app(RideOfferService::class)->excludedFor($ride->fresh()));
        $this->assertSame('searching', $ride->fresh()->status->value);
        $this->assertTrue(ride_status_log::where('ride_id', $ride->id)->where('status', 'driver_rejected')->exists());
        Queue::assertPushed(SearchForDriver::class, 1);
    }

    public function test_a_driver_cannot_reject_a_ride_that_was_offered_to_someone_else(): void
    {
        Queue::fake();
        $offered = $this->makeDriver();
        $other   = $this->makeDriver();
        $ride    = $this->makeRide();
        $this->offerRideTo($ride, $offered);

        $this->actingAsDriver($other)->postJson($this->url($ride, 'reject'))->assertStatus(403);
        $this->assertNotContains($other->id, app(RideOfferService::class)->excludedFor($ride->fresh()));
    }

    // ------------------------------------------------------------------ arrived / start

    public function test_driver_marks_arrival_and_the_rider_is_told(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'accepted', ['rider_id' => $rider->id]);

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'arrived'))->assertOk();

        $ride->refresh();
        $this->assertSame('arrived', $ride->status->value);
        $this->assertNotNull($ride->arrived_at, 'arrived_at must be stored');
        $this->assertCount(1, $this->notificationsFor($rider, RideStatus::Arrived->value));
    }

    public function test_arrival_is_only_possible_from_accepted(): void
    {
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress');

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'arrived'))->assertStatus(404);
        $this->assertSame('in_progress', $ride->fresh()->status->value);
    }

    public function test_driver_starts_the_ride_after_arriving(): void
    {
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'arrived');

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'start'))->assertOk();

        $ride->refresh();
        $this->assertSame('in_progress', $ride->status->value);
        $this->assertNotNull($ride->started_at);
    }

    public function test_the_ride_cannot_start_before_the_driver_arrived(): void
    {
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'accepted');

        $this->actingAsDriver($driver)->postJson($this->url($ride, 'start'))->assertStatus(404);
        $this->assertSame('accepted', $ride->fresh()->status->value);
    }

    // ------------------------------------------------------------------ ownership

    public function test_a_driver_cannot_move_another_drivers_ride_forward(): void
    {
        $owner    = $this->makeDriver();
        $stranger = $this->makeDriver();

        $accepted = $this->makeActiveRide($owner, 'accepted');
        $arrived  = $this->makeActiveRide($this->makeDriver(), 'arrived');
        $running  = $this->makeActiveRide($this->makeDriver(), 'in_progress');

        $this->actingAsDriver($stranger);
        $this->postJson($this->url($accepted, 'arrived'))->assertStatus(404);
        $this->postJson($this->url($arrived, 'start'))->assertStatus(404);
        $this->postJson($this->url($running, 'completed'))->assertStatus(404);

        $this->assertSame('accepted', $accepted->fresh()->status->value);
        $this->assertSame('arrived', $arrived->fresh()->status->value);
        $this->assertSame('in_progress', $running->fresh()->status->value);
    }

    // ------------------------------------------------------------------ whole trip

    public function test_a_whole_trip_from_offer_to_completion(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeRide(['rider_id' => $rider->id]);
        $this->offerRideTo($ride, $driver);

        $this->actingAsDriver($driver);
        $this->postJson($this->url($ride, 'accept'))->assertOk();
        $this->postJson($this->url($ride, 'arrived'))->assertOk();
        $this->postJson($this->url($ride, 'start'))->assertOk();
        $this->postJson($this->url($ride, 'completed'))
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $ride->refresh();
        $this->assertSame('completed', $ride->status->value);
        $this->assertNotNull($ride->ended_at);

        $statuses = ride_status_log::where('ride_id', $ride->id)->orderBy('id')->pluck('status')->all();
        $this->assertSame(['accepted', 'arrived', 'in_progress', 'completed'], $statuses);    }
}
