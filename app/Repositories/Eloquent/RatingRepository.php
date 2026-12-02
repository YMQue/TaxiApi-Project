<?php

namespace App\Repositories\Eloquent;

use App\Models\Driver;
use App\Models\Rating;

class RatingRepository
{
    public function firstOrNewForRide(int $rideId): Rating
    {
        return Rating::firstOrNew(['ride_id' => $rideId]);
    }

    public function save(Rating $rating, array $attributes): Rating
    {
        $rating->fill($attributes)->save();

        return $rating;
    }

    /** Recalculate the driver's average from riders' ratings. */
    public function refreshDriverRate(int $driverId): void
    {
        $avg = Rating::where('driver_id', $driverId)
            ->whereNotNull('rider_rating')
            ->avg('rider_rating');

        Driver::where('id', $driverId)->update(['rate' => round((float) $avg, 2)]);
    }
}
