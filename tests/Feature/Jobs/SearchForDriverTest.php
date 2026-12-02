<?php

namespace Tests\Feature\Jobs;

use App\Events\NoDriverFound;
use App\Jobs\DriverTimeout;
use App\Jobs\SearchForDriver;
use App\Models\Ride;
use App\Models\ride_status_log;
use App\Repositories\Contracts\Admin\SettingRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SearchForDriverTest extends TestCase
{
    /** ~0.011 degrees of latitude is about 1.2 km. */
    private const KM = 0.0090;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();   // keep DriverTimeout from running
    }

    private function search(Ride $ride): void
    {
        app()->call([new SearchForDriver($ride->id), 'handle']);
    }

    private function offered(Ride $ride): ?int
    {
        return Cache::get("ride:{$ride->id}:offered_driver");
    }

    public function test_the_nearest_available_driver_gets_the_offer(): void
    {
        $near = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $far  = $this->makeDriver(attrs: ['current_lat' => self::LAT + 3 * self::KM]);
        $ride = $this->makeRide();

        $this->search($ride);

        $this->assertSame($near->id, $this->offered($ride));
        $this->assertTrue(
            ride_status_log::where('ride_id', $ride->id)->where('status', 'driver_request_sent')
                ->where('note', "driver_id:{$near->id}")->exists()
        );
        Queue::assertPushed(DriverTimeout::class, fn ($job) => $job->driverId === $near->id && $job->rideId === $ride->id);
        $this->assertSame('searching', $ride->fresh()->status->value);
    }

    public function test_drivers_who_cancelled_this_ride_are_not_offered_it_again(): void
    {
        $cancelled = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $other     = $this->makeDriver(attrs: ['current_lat' => self::LAT + 3 * self::KM]);
        $ride      = $this->makeRide(['excluded_drivers' => [$cancelled->id]]);

        $this->search($ride);

        $this->assertSame($other->id, $this->offered($ride), 'the closer driver cancelled, so the next one gets it');
    }

    public function test_drivers_who_rejected_or_timed_out_are_skipped(): void
    {
        $rejected = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $other    = $this->makeDriver(attrs: ['current_lat' => self::LAT + 3 * self::KM]);
        $ride     = $this->makeRide();
        Cache::put("ride:{$ride->id}:excluded_drivers", [$rejected->id], now()->addMinutes(2));

        $this->search($ride);

        $this->assertSame($other->id, $this->offered($ride));
    }

    public function test_unavailable_drivers_are_never_offered_the_ride(): void
    {
        $this->makeDriver(attrs: ['is_online' => false]);                                   // offline
        $this->makeDriver(attrs: ['status' => 'pending']);                                  // not approved
        $this->makeDriver(attrs: ['current_lat' => self::LAT + 40 * self::KM]);             // ~48 km away
        $busy = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $this->makeActiveRide($busy, 'in_progress');                                        // already on a trip
        $ride = $this->makeRide();

        $this->search($ride);

        $this->assertNull($this->offered($ride));
        $this->assertSame('cancelled', $ride->fresh()->status->value);
    }

    public function test_with_nobody_to_offer_the_ride_is_cancelled_by_the_system(): void
    {
        Event::fake([NoDriverFound::class]);
        $ride = $this->makeRide();

        $this->search($ride);

        $ride->refresh();
        $this->assertSame('cancelled', $ride->status->value);
        $this->assertSame('system', $ride->cancelled_by);
        $this->assertSame('No driver found', $ride->cancel_reason);
        $this->assertNotNull($ride->cancelled_at);
        $this->assertTrue(ride_status_log::where('ride_id', $ride->id)->where('status', 'no_driver_found')->exists());
        Event::assertDispatched(NoDriverFound::class);
        Queue::assertNotPushed(DriverTimeout::class);
    }

    public function test_the_search_gives_up_after_the_maximum_number_of_attempts(): void
    {
        $a = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $b = $this->makeDriver(attrs: ['current_lat' => self::LAT + 2 * self::KM]);
        $this->makeDriver(attrs: ['current_lat' => self::LAT + 3 * self::KM]);   // still available, but too late
        $ride = $this->makeRide(['excluded_drivers' => [$a->id, $b->id]]);       // max_driver_search_attempts defaults to 2

        $this->search($ride);

        $this->assertNull($this->offered($ride));
        $this->assertSame('cancelled', $ride->fresh()->status->value);
    }

    public function test_a_wider_radius_setting_reaches_further_drivers(): void
    {
        $driver = $this->makeDriver(attrs: ['current_lat' => self::LAT + 10 * self::KM]);   // ~11 km
        $ride   = $this->makeRide();

        app(SettingRepositoryInterface::class)->update(['driver_search_radius_km' => 20]);
        $this->search($ride);

        $this->assertSame($driver->id, $this->offered($ride));
    }

    public function test_rides_that_are_no_longer_searching_are_left_alone(): void
    {
        $this->makeDriver();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'accepted');

        $this->search($ride);

        $this->assertSame('accepted', $ride->fresh()->status->value);
        $this->assertNull($this->offered($ride));
        Queue::assertNothingPushed();
    }

    public function test_a_timed_out_driver_is_excluded_and_the_search_continues(): void
    {
        $slow = $this->makeDriver(attrs: ['current_lat' => self::LAT + 1 * self::KM]);
        $next = $this->makeDriver(attrs: ['current_lat' => self::LAT + 3 * self::KM]);
        $ride = $this->makeRide();

        $this->search($ride);
        $this->assertSame($slow->id, $this->offered($ride));

        app()->call([new DriverTimeout($ride->id, $slow->id), 'handle']);
        Queue::assertPushed(SearchForDriver::class, 1);

        $this->search($ride);
        $this->assertSame($next->id, $this->offered($ride));
    }
}
