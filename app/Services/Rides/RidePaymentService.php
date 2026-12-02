<?php

namespace App\Services\Rides;

use App\Models\Ride;
use App\Services\WalletService;

/**
 * Moves the money when a ride completes.
 * Must run inside the caller's DB transaction (it relies on row locks).
 */
class RidePaymentService
{
    public function __construct(private WalletService $wallet) {}

    /**
     * @return array{0: string, 1: bool} [payment method actually used, fell back to cash?]
     */
    public function settle(Ride $ride, float $riderPays, float $driverEarning): array
    {
        $driverUserId = $ride->driver->user_id;
        $platformNet  = round($riderPays - $driverEarning, 2); // commission minus promo discount
        $method       = $ride->payment_method;
        $fallback     = false;

        // Check the balance under the rider wallet lock (held until the outer transaction ends).
        if ($method === 'wallet' && $riderPays > 0) {
            $riderWallet = $this->wallet->lockWallet($ride->rider_id, 'rider');

            if ($riderWallet->balance < $riderPays) {
                $method   = 'cash';
                $fallback = true;
            }
        }

        if ($method === 'wallet') {
            if ($riderPays > 0) {
                $this->wallet->debit($ride->rider_id, $riderPays, 'rider', "Payment for ride #{$ride->id}", $ride, 'ride_payment');
            }
            if ($driverEarning > 0) {
                $this->wallet->credit($driverUserId, $driverEarning, 'driver', "Earning for ride #{$ride->id}", $ride, 'ride_earning');
            }
        } else {
            // cash: the driver holds $riderPays but is owed $driverEarning, so they settle the difference
            if ($platformNet > 0) {
                $this->wallet->debit($driverUserId, $platformNet, 'driver', "Commission for ride #{$ride->id}", $ride, 'commission', allowNegative: true);
            } elseif ($platformNet < 0) {
                $this->wallet->credit($driverUserId, abs($platformNet), 'driver', "Promo compensation for ride #{$ride->id}", $ride, 'promo_compensation');
            }
        }

        // platform side: the same for both payment methods
        if ($platformNet > 0) {
            $this->wallet->creditSystem($platformNet, "Commission for ride #{$ride->id}", $ride);
        } elseif ($platformNet < 0) {
            $this->wallet->debitSystem(abs($platformNet), "Promo discount for ride #{$ride->id}", $ride);
        }

        return [$method, $fallback];
    }
}
