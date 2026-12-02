<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Exceptions\RatingException;
use App\Models\Rating;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Repositories\Eloquent\RatingRepository;
use Illuminate\Support\Facades\DB;

class RateRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private RatingRepository $ratings,
    ) {}

    /** $role: 'rider' | 'driver' */
    public function execute(int $rideId, string $role, int $actorId, int $rating, ?string $comment = null): Rating
    {
        $isRider = $role === 'rider';

        return DB::transaction(function () use ($rideId, $role, $isRider, $actorId, $rating, $comment) {
            $ride = $this->rides->findForActorForUpdate($rideId, $role, $actorId);

            if (! $ride) {
                throw RatingException::notFound();
            }

            if ($ride->status !== RideStatus::Completed) {
                throw RatingException::notCompleted();
            }

            $record = $this->ratings->firstOrNewForRide($ride->id);

            $ratingCol  = $isRider ? 'rider_rating'  : 'driver_rating';
            $commentCol = $isRider ? 'rider_comment' : 'driver_comment';

            if ($record->{$ratingCol} !== null) {
                throw RatingException::alreadyRated();
            }

            $this->ratings->save($record, [
                'rider_id'  => $ride->rider_id,
                'driver_id' => $ride->driver_id,
                $ratingCol  => $rating,
                $commentCol => $comment,
            ]);

            if ($isRider) {
                $this->ratings->refreshDriverRate($ride->driver_id);
            }

            return $record;
        });
    }
}
