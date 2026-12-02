<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;

class StartRide
{
    public function __construct(private RideRepositoryInterface $rides) {}

    public function execute(int $rideId, int $driverId): Ride
    {
        $ride = $this->rides->findForDriverInStatus($rideId, $driverId, 'arrived');

        $this->rides->update($ride, [
            'status'     => RideStatus::InProgress,
            'started_at' => now(),
        ]);

        $this->rides->logStatus($ride->id, RideStatus::InProgress, 'driver', "driver_id:{$driverId}");

        return $ride;
    }
}
