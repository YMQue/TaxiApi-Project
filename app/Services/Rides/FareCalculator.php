<?php

namespace App\Services\Rides;

use App\Exceptions\PromoCodeException;
use App\Models\CarType;
use App\Services\PromoCodeService;
use Carbon\CarbonInterface;

class FareCalculator
{
    private const AVG_SPEED_KM_PER_MINUTE = 0.5;
    private const EARTH_RADIUS_KM         = 6371;

    public function __construct(private PromoCodeService $promos) {}

    /** One estimate per active car type. */
    public function estimate(array $data, ?int $riderId = null): array
    {
        $distanceKm = $this->distanceKm(
            $data['pickup_lat'], $data['pickup_lng'],
            $data['drop_lat'], $data['drop_lng'],
        );
        $durationMinutes = $distanceKm > 0 ? $distanceKm / self::AVG_SPEED_KM_PER_MINUTE : 1;
        $promoCode       = $data['promo_code'] ?? null;
        $now             = now();

        return CarType::with(['pricingRules' => fn ($q) => $q->where('is_active', true)])
            ->get()
            ->map(fn (CarType $carType) => $this->estimateFor(
                $carType, $distanceKm, $durationMinutes, $now, $promoCode, $riderId
            ))
            ->toArray();
    }

    private function estimateFor(
        CarType $carType,
        float $distanceKm,
        float $durationMinutes,
        CarbonInterface $now,
        ?string $promoCode,
        ?int $riderId
    ): array {
        $price = $carType->priceAt($now);

        $fare = $price['base_fare']
            + ($distanceKm * $price['per_km'])
            + ($durationMinutes * $price['per_minute']);
        $fare = max($fare, $price['min_fare']);

        $estimate = [
            'car_type_id'      => $carType->id,
            'type'             => $carType->type,
            'icon'             => $carType->icon,
            'capacity'         => $carType->capacity,
            'distance_km'      => round($distanceKm, 2),
            'duration_minutes' => round($durationMinutes),
            'estimated_fare'   => round($fare, 2),
            'pricing_rule'     => $price['pricing_rule_name'],
        ];

        // promo preview (only when a code and a rider are given)
        if ($promoCode && $riderId) {
            try {
                $promo = $this->promos->validate($promoCode, $riderId, $estimate['estimated_fare']);

                $estimate['promo_applied']       = true;
                $estimate['discount']            = $promo['discount'];
                $estimate['fare_after_discount'] = $promo['fare_after'];
                $estimate['promo_message']       = null;
            } catch (PromoCodeException $e) {
                $estimate['promo_applied']       = false;
                $estimate['discount']            = 0;
                $estimate['fare_after_discount'] = $estimate['estimated_fare'];
                $estimate['promo_message']       = $e->getMessage();
            }
        }

        return $estimate;
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;

        return self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
