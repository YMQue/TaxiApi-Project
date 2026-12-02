<?php

namespace App\Repositories\Contracts;

use App\Enums\RideStatus;
use App\Models\Ride;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Data access only: no pricing, payments, notifications or business rules here.
 */
interface RideRepositoryInterface
{
    public function findOrFail(int $id): Ride;

    public function findForUpdate(int $id): Ride;

    public function findForRider(int $rideId, int $riderId): ?Ride;

    public function paginateForRider(int $riderId, int $perPage = 15, ?string $status = null): LengthAwarePaginator;

    public function riderHasActiveRide(int $riderId): bool;

    public function driverHasActiveRide(int $driverId, bool $lock = false): bool;

    /** Locked row, must still be in "searching" status. */
    public function findSearchingForUpdate(int $rideId): Ride;

    public function findForDriverInStatus(int $rideId, int $driverId, string $status, bool $lock = false): Ride;

    /** $role: 'rider' | 'driver'. Locked row owned by that actor, or null. */
    public function findForActorForUpdate(int $rideId, string $role, int $actorId): ?Ride;

    public function create(array $attributes): Ride;

    public function update(Ride $ride, array $attributes): Ride;

    public function logStatus(int $rideId, RideStatus|string $status, string $changedBy, ?string $note = null): void;
}
