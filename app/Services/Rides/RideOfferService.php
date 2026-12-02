<?php

namespace App\Services\Rides;

use App\Exceptions\BusinessRuleException;
use App\Models\Ride;
use Illuminate\Support\Facades\Cache;

/**
 * Who the ride is currently offered to + which drivers must be skipped.
 * One place for both exclusion sources:
 *   - rides.excluded_drivers (DB)  -> drivers who cancelled after accepting
 *   - cache                        -> drivers who rejected the offer (short-lived)
 * SearchForDriver should call excludedFor() instead of reading either one directly.
 */
class RideOfferService
{
    private const REJECT_TTL_MINUTES = 2;

    public function assertOffered(int $rideId, int $driverId): void
    {
        if ((int) Cache::get($this->offerKey($rideId)) !== $driverId) {
            throw new BusinessRuleException('This ride was not offered to you', 403);
        }
    }

    public function clearOffer(int $rideId): void
    {
        Cache::forget($this->offerKey($rideId));
    }

    public function excludeAfterReject(int $rideId, int $driverId): void
    {
        $key      = $this->excludedKey($rideId);
        $excluded = Cache::get($key, []);
        $excluded[] = $driverId;

        Cache::put($key, array_values(array_unique($excluded)), now()->addMinutes(self::REJECT_TTL_MINUTES));
    }

    /** @return int[] */
    public function excludedFor(Ride $ride): array
    {
        return array_values(array_unique(array_map('intval', array_merge(
            $ride->excluded_drivers ?? [],
            Cache::get($this->excludedKey($ride->id), []),
        ))));
    }

    private function offerKey(int $rideId): string
    {
        return "ride:{$rideId}:offered_driver";
    }

    private function excludedKey(int $rideId): string
    {
        return "ride:{$rideId}:excluded_drivers";
    }
}
