<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Repositories\Contracts\Admin\SettingRepositoryInterface;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\PromoCodeService;
use App\Services\Rides\RideNotifier;
use App\Services\Rides\RidePaymentService;
use Illuminate\Support\Facades\DB;

class CompleteRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private PromoCodeService $promos,
        private SettingRepositoryInterface $settings,
        private RidePaymentService $payments,
        private RideNotifier $notifier,
    ) {}

    public function execute(int $rideId, int $driverId): Ride
    {
        $ride = DB::transaction(function () use ($rideId, $driverId) {
            $ride = $this->rides->findForDriverInStatus($rideId, $driverId, 'in_progress', lock: true);

            $fare      = (float) $ride->estimated_fare;
            $discount  = $this->promos->applyToRide($ride, $fare);
            $riderPays = round($fare - $discount, 2);

            $commissionRate = (float) $this->settings->get('commission_rate');
            $commission     = round($fare * $commissionRate, 2);
            $driverEarning  = round($fare - $commission, 2);

            [$method, $fallback] = $this->payments->settle($ride, $riderPays, $driverEarning);

            $this->rides->update($ride, [
                'status'            => RideStatus::Completed,
                'payment_method'    => $method,
                'payment_fallback'  => $fallback,   // boolean column, default false, in $fillable
                'final_fare'        => $riderPays,
                'commission_amount' => $commission,
                'driver_earning'    => $driverEarning,
                'ended_at'          => now(),
            ]);

            $this->rides->logStatus($ride->id, RideStatus::Completed, 'driver', "driver_id:{$driverId}");

            return $ride;
        });

        // after commit
        $this->notifier->completed($ride);

        return $ride;
    }
}
