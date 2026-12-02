<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Exceptions\BusinessRuleException;
use App\Jobs\SearchForDriver;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\Rides\CancellationFeeService;
use App\Services\Rides\RideNotifier;
use Illuminate\Support\Facades\DB;

class CancelRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private CancellationFeeService $fees,
        private RideNotifier $notifier,
    ) {}

    /** $by: 'rider' | 'driver' */
    public function execute(int $rideId, string $by, int $actorId, ?string $reason = null): Ride
    {
        $ride = DB::transaction(function () use ($rideId, $by, $actorId, $reason) {
            $ride = $this->rides->findForUpdate($rideId);

            $this->assertCanCancel($ride, $by, $actorId);

            // before any change to the ride row (needs its current status and driver)
            $charged = $this->fees->chargeFor($ride, $by);

            $by === 'rider'
                ? $this->cancelByRider($ride, $reason)
                : $this->cancelByDriver($ride, $actorId, $reason);

            $ride = $ride->fresh();
            $ride->cancellation_fee = $charged; // dynamic attribute, not saved

            return $ride;
        });

        // transaction committed: now notify / re-dispatch
        if ($by === 'rider') {
            $this->notifier->riderCancelled($ride);
        } else {
            SearchForDriver::dispatch($ride->id);
            $this->notifier->driverCancelled($ride);
        }

        return $ride;
    }

    private function assertCanCancel(Ride $ride, string $by, int $actorId): void
    {
        $owns = $by === 'rider'
            ? $ride->rider_id === $actorId
            : $ride->driver_id === $actorId;

        if (! $owns) {
            throw new BusinessRuleException('Ride not found', 404);
        }

         $cancellable = $by === 'rider'
        ? [RideStatus::Searching, RideStatus::Accepted, RideStatus::Arrived]
        : [RideStatus::Accepted, RideStatus::Arrived];

        if (! in_array($ride->status, $cancellable, true)) {
            throw new BusinessRuleException('This ride can no longer be cancelled.', 409);
        }
    }

    private function cancelByRider(Ride $ride, ?string $reason): void
    {
        $this->rides->update($ride, [
            'status'        => RideStatus::Cancelled,
            'cancelled_by'  => 'rider',
            'cancel_reason' => $reason,
            'cancelled_at'  => now(),
        ]);

        $this->rides->logStatus($ride->id, RideStatus::Cancelled, 'rider', $reason);
    }

    /** The ride goes back to searching; the cancelling driver is excluded from the next search. */
    private function cancelByDriver(Ride $ride, int $driverId, ?string $reason): void
    {
        $excluded = collect($ride->excluded_drivers ?? [])
            ->push($driverId)->unique()->values()->all();

        $this->rides->update($ride, [
            'status'           => RideStatus::Searching,
            'driver_id'        => null,
            'accepted_at'      => null,
            'excluded_drivers' => $excluded,
        ]);

        $this->rides->logStatus($ride->id, RideStatus::Searching, 'driver', $reason);
    }
}
