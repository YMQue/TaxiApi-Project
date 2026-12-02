<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\Rides\RideNotifier;
use App\Services\Rides\RideOfferService;
use Illuminate\Support\Facades\DB;

class AcceptRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private RideOfferService $offers,
        private RideNotifier $notifier,
    ) {}

    public function execute(int $rideId, int $driverId): Ride
    {
        $ride = DB::transaction(function () use ($rideId, $driverId) {
            // lock the row so two drivers can't accept the same ride
            $ride = $this->rides->findSearchingForUpdate($rideId);

            $this->offers->assertOffered($rideId, $driverId);

            if ($this->rides->driverHasActiveRide($driverId, lock: true)) {
                throw new BusinessRuleException('You already have an active ride', 409);
            }

            $this->rides->update($ride, [
                'driver_id'   => $driverId,
                'status'      => RideStatus::Accepted,
                'accepted_at' => now(),
            ]);

            $this->rides->logStatus($ride->id, RideStatus::Accepted , 'driver', "driver_id:{$driverId}");

            return $ride;
        });

        // after commit
        $this->offers->clearOffer($rideId);

        $ride->load('rider', 'driver.user');
        $this->notifier->accepted($ride);

        return $ride;
    }
}
