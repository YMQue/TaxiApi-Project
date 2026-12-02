<?php

namespace Tests\Feature\Rides;

use App\Models\Driver;
use App\Models\Rating;
use Tests\TestCase;

class RatingTest extends TestCase
{
    private function riderRates($rider, $ride, int $stars = 5, ?string $comment = null)
    {
        return $this->actingAsRider($rider)->postJson("/api/rider/rides/{$ride->id}/rate", [
            'rider_rating' => $stars, 'rider_comment' => $comment,
        ]);
    }

    private function driverRates($driver, $ride, int $stars = 5)
    {
        return $this->actingAsDriver($driver)->postJson("/api/driver/rides/{$ride->id}/rate", ['driver_rating' => $stars]);
    }

    public function test_rider_rates_a_completed_ride(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);

        $this->riderRates($rider, $ride, 5, 'great driver')
            ->assertCreated()
            ->assertJsonPath('data.rider_comment', 'great driver')
            ->assertJson(fn ($json) => $json->where('data.rider_rating', fn ($v) => (int) $v === 5)->etc());

        $this->assertSame($driver->id, Rating::where('ride_id', $ride->id)->value('driver_id'));
    }

    public function test_the_drivers_average_follows_the_riders_ratings(): void
    {
        $driver = $this->makeDriver();

        foreach ([5, 4] as $stars) {
            $rider = $this->makeRider();
            $ride  = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);
            $this->riderRates($rider, $ride, $stars)->assertCreated();
        }

        $this->assertEquals(4.5, (float) Driver::find($driver->id)->rate);
    }

    public function test_a_ride_can_only_be_rated_once_by_each_side(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);

        $this->riderRates($rider, $ride, 5)->assertCreated();
        $this->riderRates($rider, $ride, 1)->assertStatus(409);

        $this->driverRates($driver, $ride, 4)->assertCreated();
        $this->driverRates($driver, $ride, 1)->assertStatus(409);

        $rating = Rating::where('ride_id', $ride->id)->first();
        $this->assertSame('5', (string) $rating->rider_rating);
        $this->assertSame('4', (string) $rating->driver_rating);
        $this->assertSame(1, Rating::where('ride_id', $ride->id)->count());
        $this->assertEquals(5.0, (float) $driver->fresh()->rate, 'the second attempt must not change the average');
    }

    public function test_the_driver_rating_the_rider_does_not_touch_his_own_average(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);

        $this->driverRates($driver, $ride, 3)->assertCreated();

        $this->assertNull($driver->fresh()->rate);
    }

    public function test_a_ride_that_is_not_finished_cannot_be_rated(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'in_progress', ['rider_id' => $rider->id]);

        $this->riderRates($rider, $ride)->assertStatus(422);
        $this->driverRates($driver, $ride)->assertStatus(422);
        $this->assertSame(0, Rating::count());
    }

    public function test_only_the_people_on_the_ride_can_rate_it(): void
    {
        $rider    = $this->makeRider();
        $driver   = $this->makeDriver();
        $ride     = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);

        $this->riderRates($this->makeRider(), $ride)->assertStatus(404);
        $this->driverRates($this->makeDriver(), $ride)->assertStatus(404);
        $this->assertSame(0, Rating::count());
    }

    public function test_ratings_must_be_between_one_and_five(): void
    {
        $rider  = $this->makeRider();
        $driver = $this->makeDriver();
        $ride   = $this->makeActiveRide($driver, 'completed', ['rider_id' => $rider->id]);

        $this->riderRates($rider, $ride, 6)->assertStatus(422);
        $this->riderRates($rider, $ride, 0)->assertStatus(422);
        $this->assertSame(0, Rating::count());
    }
}
