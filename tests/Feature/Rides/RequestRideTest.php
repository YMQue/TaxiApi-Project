<?php

namespace Tests\Feature\Rides;

use App\Jobs\SearchForDriver;
use App\Models\CarType;
use App\Models\PromoCode;
use App\Models\Ride;
use App\Models\ride_status_log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RequestRideTest extends TestCase
{
    private function trip(array $extra = []): array
    {
        return $extra + [
            'pickup_lat' => self::LAT,
            'pickup_lng' => self::LNG,
            'drop_lat'   => self::LAT + 0.05,
            'drop_lng'   => self::LNG + 0.05,
        ];
    }

    private function requestBody(array $extra = []): array
    {
        return $this->trip($extra + [
            'car_type_id'    => CarType::where('type', 'Economy')->value('id'),
            'payment_method' => 'cash',
        ]);
    }

    public function test_estimate_returns_a_fare_for_every_car_type(): void
    {
        $rider = $this->makeRider();

        $response = $this->actingAsRider($rider)
            ->postJson('/api/rider/rides/estimate', $this->trip())
            ->assertOk();

        $estimates = collect($response->json('data'));
        $this->assertCount(3, $estimates);

        foreach ($estimates as $estimate) {
            $carType = CarType::find($estimate['car_type_id']);
            $this->assertGreaterThanOrEqual((float) $carType->min_fare, $estimate['estimated_fare']);
            $this->assertGreaterThan(0, $estimate['distance_km']);
        }

        $economy = $estimates->firstWhere('type', 'Economy')['estimated_fare'];
        $xl      = $estimates->firstWhere('type', 'XL')['estimated_fare'];
        $this->assertGreaterThan($economy, $xl);
    }

    public function test_estimate_previews_a_valid_promo_and_explains_an_invalid_one(): void
    {
        PromoCode::create(['code' => 'SAVE5', 'type' => 'fixed', 'value' => 5, 'is_active' => true]);
        $rider = $this->makeRider();

        $ok = $this->actingAsRider($rider)
            ->postJson('/api/rider/rides/estimate', $this->trip(['promo_code' => 'save5']))
            ->assertOk();
        $first = $ok->json('data.0');
        $this->assertTrue($first['promo_applied']);
        $this->assertEquals(5, $first['discount']);

        $bad = $this->postJson('/api/rider/rides/estimate', $this->trip(['promo_code' => 'NOPE']))->assertOk();
        $this->assertFalse($bad->json('data.0.promo_applied'));
        $this->assertNotNull($bad->json('data.0.promo_message'));
    }

    public function test_requesting_a_ride_creates_a_searching_ride_and_starts_the_search(): void
    {
        Queue::fake();
        $rider = $this->makeRider();

        $response = $this->actingAsRider($rider)
            ->postJson('/api/rider/rides/request', $this->requestBody())
            ->assertCreated();

        $ride = Ride::findOrFail($response->json('data.id'));
        $this->assertSame('searching', $ride->status->value);
        $this->assertSame($rider->id, $ride->rider_id);
        $this->assertNull($ride->driver_id);
        $this->assertSame('cash', $ride->payment_method);
        $this->assertGreaterThan(0, (float) $ride->estimated_fare);

        $this->assertTrue(ride_status_log::where('ride_id', $ride->id)->where('status', 'searching')->exists());
        Queue::assertPushed(SearchForDriver::class, 1);
    }

    public function test_the_stored_fare_matches_the_estimate_for_that_car_type(): void
    {
        Queue::fake();
        $rider = $this->makeRider();
        $this->actingAsRider($rider);

        $estimate = collect($this->postJson('/api/rider/rides/estimate', $this->trip())->json('data'))
            ->firstWhere('type', 'Economy');

        $ride = Ride::findOrFail(
            $this->postJson('/api/rider/rides/request', $this->requestBody())->json('data.id')
        );

        $this->assertEquals($estimate['estimated_fare'], (float) $ride->estimated_fare);
    }

    public function test_payment_method_is_required_and_must_be_cash_or_wallet(): void
    {
        $this->actingAsRider($this->makeRider());

        $this->postJson('/api/rider/rides/request', $this->trip(['car_type_id' => CarType::firstOrFail()->id]))
            ->assertStatus(422);

        $this->postJson('/api/rider/rides/request', $this->requestBody(['payment_method' => 'bitcoin']))
            ->assertStatus(422);
    }

    public function test_unknown_car_type_is_rejected(): void
    {
        $this->actingAsRider($this->makeRider())
            ->postJson('/api/rider/rides/request', $this->requestBody(['car_type_id' => 9999]))
            ->assertStatus(422);
    }

    public function test_a_rider_cannot_have_two_active_rides(): void
    {
        Queue::fake();
        $rider = $this->makeRider();
        $this->actingAsRider($rider);

        $this->postJson('/api/rider/rides/request', $this->requestBody())->assertCreated();
        $this->postJson('/api/rider/rides/request', $this->requestBody())->assertStatus(422);

        $this->assertSame(1, Ride::where('rider_id', $rider->id)->count());
        Queue::assertPushed(SearchForDriver::class, 1);
    }

    public function test_a_new_ride_is_allowed_after_the_previous_one_finished(): void
    {
        Queue::fake();
        $rider = $this->makeRider();
        $this->makeRide(['rider_id' => $rider->id, 'status' => 'completed']);
        $this->makeRide(['rider_id' => $rider->id, 'status' => 'cancelled']);

        $this->actingAsRider($rider)
            ->postJson('/api/rider/rides/request', $this->requestBody())
            ->assertCreated();
    }

    public function test_wallet_payment_needs_enough_balance_at_request_time(): void
    {
        Queue::fake();
        $poor = $this->makeRider(balance: 1);

        $this->actingAsRider($poor)
            ->postJson('/api/rider/rides/request', $this->requestBody(['payment_method' => 'wallet']))
            ->assertStatus(422);
        $this->assertSame(0, Ride::count());

        $rich = $this->makeRider(balance: 500);
        $this->actingAsRider($rich)
            ->postJson('/api/rider/rides/request', $this->requestBody(['payment_method' => 'wallet']))
            ->assertCreated();
    }

    public function test_a_valid_promo_code_is_attached_to_the_ride(): void
    {
        Queue::fake();
        $promo = PromoCode::create(['code' => 'SAVE5', 'type' => 'fixed', 'value' => 5, 'is_active' => true]);

        $response = $this->actingAsRider($this->makeRider())
            ->postJson('/api/rider/rides/request', $this->requestBody(['promo_code' => 'SAVE5']))
            ->assertCreated();

        $this->assertSame($promo->id, Ride::find($response->json('data.id'))->promo_code_id);
    }

    public function test_an_invalid_promo_code_blocks_the_request(): void
    {
        Queue::fake();

        $this->actingAsRider($this->makeRider())
            ->postJson('/api/rider/rides/request', $this->requestBody(['promo_code' => 'NOPE']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['promo_code'], 'error');

        $this->assertSame(0, Ride::count());
    }

    public function test_rider_sees_only_their_own_rides(): void
    {
        $me    = $this->makeRider();
        $other = $this->makeRider();
        $mine  = $this->makeRide(['rider_id' => $me->id]);
        $theirs = $this->makeRide(['rider_id' => $other->id]);

        $this->actingAsRider($me);

        $this->getJson("/api/rider/rides/{$mine->id}")->assertOk()->assertJsonPath('data.id', $mine->id);
        $this->getJson("/api/rider/rides/{$theirs->id}")->assertStatus(404);

        $ids = collect($this->getJson('/api/rider/rides')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));
    }

    public function test_ride_list_can_be_filtered_by_status(): void
    {
        $rider = $this->makeRider();
        $done  = $this->makeRide(['rider_id' => $rider->id, 'status' => 'completed']);
        $this->makeRide(['rider_id' => $rider->id, 'status' => 'cancelled']);

        $ids = collect(
            $this->actingAsRider($rider)->getJson('/api/rider/rides?status=completed')->json('data')
        )->pluck('id');

        $this->assertSame([$done->id], $ids->all());
    }
}
