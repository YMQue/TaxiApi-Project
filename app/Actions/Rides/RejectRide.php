<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\Rides\RideOfferService;

class RejectRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private RideOfferService $offers,
    ) {}

    public function execute(int $rideId, int $driverId): void
    {
        $ride = $this->rides->findOrFail($rideId);

        $this->offers->assertOffered($ride->id, $driverId);

        if ($this->rides->driverHasActiveRide($driverId)) {
            throw new BusinessRuleException('You already have an active ride', 409);
        }

        $this->offers->excludeAfterReject($ride->id, $driverId);

        $this->rides->logStatus($ride->id, 'driver_rejected', 'driver', "driver_id:{$driverId}");
    }
}
