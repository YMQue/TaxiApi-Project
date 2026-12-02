<?php

namespace App\Enums;

enum RideStatus: string
{
    case Searching  = 'searching';
    case Accepted   = 'accepted';
    case Arrived    = 'arrived';
    case InProgress = 'in_progress';
    case Completed  = 'completed';
    case Cancelled  = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Searching  => 'Searching for a driver',
            self::Accepted   => 'Driver accepted',
            self::Arrived    => 'Driver arrived',
            self::InProgress => 'Ride in progress',
            self::Completed  => 'Completed',
            self::Cancelled  => 'Cancelled',
        };
    }

    /** Statuses that can never change again. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled], true);
    }

    /** Statuses that mean the ride is still ongoing. */
    public static function active(): array
    {
        return [self::Searching, self::Accepted, self::Arrived, self::InProgress];
    }

    /** Statuses a ride can move to from the current one. */
    public function allowedTransitions(): array
    {
         return match ($this) {
        self::Searching  => [self::Accepted, self::Cancelled],
        self::Accepted   => [self::Arrived, self::Cancelled, self::Searching],
        self::Arrived    => [self::InProgress, self::Cancelled, self::Searching],
        self::InProgress => [self::Completed],
        self::Completed,
        self::Cancelled  => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Plain string values, handy for validation rules and migrations. */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
