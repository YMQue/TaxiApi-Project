<?php

namespace App\Services\Rides;

use App\Enums\RideStatus;
use App\Models\Ride;
use App\Services\NotificationService;

/** All ride-related push notification texts live here. Call after the DB transaction commits. */
class RideNotifier
{
    public function __construct(private NotificationService $notifications) {}

    public function accepted(Ride $ride): void
    {
        $ride->loadMissing('rider', 'driver.user');

        $this->notifications->send(
            $ride->rider,
            RideStatus::Accepted->value,
            'Driver on the way',
            "{$ride->driver->user->name} accepted your ride and is heading to you.",
            ['ride_id' => $ride->id],
        );
    }

    public function arrived(Ride $ride): void
    {
        $ride->loadMissing('rider');

        $this->notifications->send(
            $ride->rider,
             RideStatus::Arrived->value,
            'Your driver has arrived',
            'Your driver is waiting at the pickup point.',
            ['ride_id' => $ride->id],
        );
    }

    /** Only notifies when the wallet payment fell back to cash. */
    public function completed(Ride $ride): void
    {
        if (! $ride->payment_fallback) {
            return;
        }

        $ride->loadMissing('rider', 'driver.user');

        $this->notifications->send(
            $ride->rider,
            'payment',
            'Pay in cash',
            "Your wallet balance was not enough. Please pay {$ride->final_fare} in cash to the driver.",
            ['ride_id' => $ride->id],
        );

        $this->notifications->send(
            $ride->driver->user,
            'payment',
            'Collect cash',
            "The rider will pay {$ride->final_fare} in cash.",
            ['ride_id' => $ride->id],
        );
    }

    public function riderCancelled(Ride $ride): void
    {
        $ride->loadMissing('driver.user');

        // driver_id is still set, so tell the driver (nobody if the ride was still searching)
        if ($ride->driver) {
            $this->notifications->send(
                $ride->driver->user,
                 RideStatus::Cancelled->value,
                'Ride cancelled',
                'The rider cancelled the ride.',
                ['ride_id' => $ride->id],
            );
        }
    }

    public function driverCancelled(Ride $ride): void
    {
        $ride->loadMissing('rider');

        $this->notifications->send(
            $ride->rider,
            RideStatus::Cancelled->value,
            'Driver cancelled',
            'Your driver cancelled. We are looking for another driver.',
            ['ride_id' => $ride->id, 'status' => $ride->status],
        );
    }
}
