<?php

namespace App\Services\Rides;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Repositories\Contracts\Admin\SettingRepositoryInterface;
use App\Services\WalletService;

class CancellationFeeService
{
    public function __construct(
        private WalletService $wallet,
        private SettingRepositoryInterface $settings,
    ) {}

    /**
     * Calculates and charges the cancellation fee. Returns the amount actually charged.
     * Call it BEFORE the ride row is modified (it needs $ride->driver / $ride->status).
     */
    public function chargeFor(Ride $ride, string $by): float
    {
        $fee = $this->feeFor($ride);

        return $fee > 0 ? $this->charge($ride, $by, $fee) : 0.0;
    }

    private function feeFor(Ride $ride): float
    {
        if ($ride->status === RideStatus::Searching) {
            return 0.0;
        }

        return (float) $this->settings->get('cancellation_fee', 5);
    }

    private function charge(Ride $ride, string $by, float $fee): float
    {
        $driver = $ride->driver;

        $payerId   = $by === 'rider' ? $ride->rider_id : $driver->user_id;
        $payerType = $by;

        $balance = (float) $this->wallet->getWallet($payerId, $payerType)->balance;
        $fee     = min($fee, $balance);

        if ($fee <= 0) {
            return 0.0;
        }

        $this->wallet->debit($payerId, $fee, $payerType, "Cancellation fee for ride #{$ride->id}", $ride, 'cancellation_fee');

        if ($by === 'rider') {
            $this->wallet->credit($driver->user_id, $fee, 'driver', "Cancellation compensation for ride #{$ride->id}", $ride, 'cancellation_compensation');
        } else {
            $this->wallet->creditSystem($fee, "Driver cancellation fee for ride #{$ride->id}", $ride, 'cancellation_fee');
        }

        return $fee;
    }
}
