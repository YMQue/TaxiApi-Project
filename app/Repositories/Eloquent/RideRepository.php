<?php

namespace App\Repositories\Eloquent;

use App\Enums\RideStatus;
use App\Models\ride_status_log;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class RideRepository implements RideRepositoryInterface
{
    private const ACTIVE_FOR_DRIVER = ['accepted', 'arrived', 'in_progress'];
    private const FINISHED          = ['completed', 'cancelled'];

    public function findOrFail(int $id): Ride
    {
        return Ride::findOrFail($id);
    }

    public function findForUpdate(int $id): Ride
    {
        return Ride::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function findForRider(int $rideId, int $riderId): ?Ride
    {
        return Ride::with(['driver.user', 'carType'])
            ->where('id', $rideId)
            ->where('rider_id', $riderId)   // a rider must never see someone else's ride
            ->first();
    }

    public function paginateForRider(int $riderId, int $perPage = 15, ?string $status = null): LengthAwarePaginator
    {
        return Ride::query()
            ->where('rider_id', $riderId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->with(['driver.user:id,name,phone_number', 'carType:id,type'])
            ->latest()
            ->paginate($perPage);
    }

    public function riderHasActiveRide(int $riderId): bool
    {
        return Ride::where('rider_id', $riderId)
            ->whereNotIn('status', self::FINISHED)
            ->exists();
    }

    public function driverHasActiveRide(int $driverId, bool $lock = false): bool
    {
        $query = Ride::where('driver_id', $driverId)
            ->whereIn('status', self::ACTIVE_FOR_DRIVER);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    public function findSearchingForUpdate(int $rideId): Ride
    {
        return Ride::whereKey($rideId)
            ->where('status', RideStatus::Searching)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function findForDriverInStatus(int $rideId, int $driverId, string $status, bool $lock = false): Ride
    {
        $query = Ride::with('driver')
            ->whereKey($rideId)
            ->where('driver_id', $driverId)
            ->where('status', $status);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    public function findForActorForUpdate(int $rideId, string $role, int $actorId): ?Ride
    {
        return Ride::whereKey($rideId)
            ->where($role === 'rider' ? 'rider_id' : 'driver_id', $actorId)
            ->lockForUpdate()
            ->first();
    }

    public function create(array $attributes): Ride
    {
        return Ride::create($attributes);
    }

    public function update(Ride $ride, array $attributes): Ride
    {
        $ride->update($attributes);

        return $ride;
    }

    public function logStatus(int $rideId, RideStatus|string $status, string $changedBy, ?string $note = null): void
    {
        ride_status_log::create([
            'ride_id'    => $rideId,
            'status'  => $status instanceof RideStatus ? $status->value : $status,
            'changed_by' => $changedBy,
            'note'       => $note,
        ]);
    }
}
