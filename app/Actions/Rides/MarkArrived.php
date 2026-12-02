<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\Rides\RideNotifier;

class MarkArrived
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private RideNotifier $notifier,
    ) {}

    public function execute(int $rideId, int $driverId): Ride
    {
        $ride = $this->rides->findForDriverInStatus($rideId, $driverId, 'accepted');

        $this->rides->update($ride, [
            'status'  => RideStatus::Arrived,
            'arrived_at' => now(),   
        ]);

        $this->rides->logStatus($ride->id, RideStatus::Arrived, 'driver', "driver_id:{$driverId}");

        $this->notifier->arrived($ride);

        return $ride;
    }
}
