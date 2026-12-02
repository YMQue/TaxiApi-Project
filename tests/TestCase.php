<?php

namespace Tests;

use App\Models\Admin;
use App\Models\CarType;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Ride;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Riyadh city centre: every helper places people here unless told otherwise. */
    protected const LAT = 24.7136;
    protected const LNG = 46.6753;

    private static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // settings (commission 20%, cancellation fee 5, min withdrawal 50...), super admin, car types, platform wallet
        $this->seed(DatabaseSeeder::class);
    }

    // ------------------------------------------------------------------ people

    protected function makeRider(float $balance = 0, array $attrs = []): User
    {
        $user = User::create($attrs + [
            'name'         => 'Rider ' . ++self::$seq,
            'phone_number' => '+9665' . str_pad((string) (10000000 + self::$seq), 8, '0', STR_PAD_LEFT),
            'status'       => 'active',
            'is_driver'    => false,
        ]);

        $this->setBalance($user->id, 'rider', $balance);

        return $user;
    }

    protected function makeDriver(float $balance = 0, array $attrs = [], ?User $user = null): Driver
    {
        $user ??= $this->makeRider(0, ['is_driver' => true]);

        $driver = Driver::create($attrs + [
            'user_id'        => $user->id,
            'car_type_id'    => CarType::firstOrFail()->id,
            'license_number' => 'LIC-' . ++self::$seq,
            'plate_number'   => 'PLT-' . self::$seq,
            'is_online'      => true,
            'current_lat'    => self::LAT,
            'current_lng'    => self::LNG,
            'status'         => 'approved',
        ]);

        $this->setBalance($user->id, 'driver', $balance);

        return $driver->load('user');
    }

    protected function makeAdmin(array $permissions = [], string $role = 'super'): Admin
    {
        return Admin::create([
            'name'        => 'Admin ' . ++self::$seq,
            'email'       => 'admin' . self::$seq . '@example.test',
            'password'    => 'secret-password',
            'role'        => $role,
            'permissions' => $permissions,
        ]);
    }

    protected function actingAsRider(User $rider): static
    {
        Sanctum::actingAs($rider, ['*']);

        return $this;
    }

    protected function actingAsDriver(Driver $driver): static
    {
        Sanctum::actingAs($driver->user, ['*']);

        return $this;
    }

    protected function actingAsAdmin(Admin $admin): static
    {
        Sanctum::actingAs($admin, ['*'], 'admin');

        return $this;
    }

    // ------------------------------------------------------------------ rides

    protected function makeRide(array $attrs = []): Ride
    {
        $riderId = $attrs['rider_id'] ?? $this->makeRider()->id;

        return Ride::create($attrs + [
            'rider_id'       => $riderId,
            'car_type_id'    => CarType::firstOrFail()->id,
            'status'         => 'searching',
            'pickup_lat'     => self::LAT,
            'pickup_lng'     => self::LNG,
            'drop_lat'       => self::LAT + 0.05,
            'drop_lng'       => self::LNG + 0.05,
            'estimated_fare' => 50.00,
            'payment_method' => 'cash',
        ]);
    }

    /** A ride that a driver already accepted (and optionally moved further). */
    protected function makeActiveRide(Driver $driver, string $status = 'accepted', array $attrs = []): Ride
    {
        return $this->makeRide($attrs + [
            'driver_id'   => $driver->id,
            'status'      => $status,
            'accepted_at' => now(),
        ]);
    }

    /** Mimic SearchForDriver having offered the ride to this driver. */
    protected function offerRideTo(Ride $ride, Driver $driver): void
    {
        Cache::put("ride:{$ride->id}:offered_driver", $driver->id, now()->addMinutes(5));
    }

    // ------------------------------------------------------------------ money

    protected function setBalance(int $ownerId, string $type, float $balance): Wallet
    {
        return Wallet::updateOrCreate(
            ['user_id' => $ownerId, 'user_type' => $type],
            ['balance' => $balance, 'currency' => 'SAR'],
        );
    }

    protected function balance(int $ownerId, string $type): float
    {
        return (float) (Wallet::where('user_id', $ownerId)->where('user_type', $type)->value('balance') ?? 0);
    }

    protected function riderBalance(User $rider): float
    {
        return $this->balance($rider->id, 'rider');
    }

    protected function driverBalance(Driver $driver): float
    {
        return $this->balance($driver->user_id, 'driver');
    }

    protected function platformBalance(): float
    {
        return $this->balance(Admin::where('role', 'super')->value('id'), 'admin');
    }

    /** Sum of every wallet: must not change when money only moves between wallets. */
    protected function totalMoney(): float
    {
        return round((float) Wallet::sum('balance'), 2);
    }

    // ------------------------------------------------------------ notifications

    /** In-app notifications stored for a user (riders and drivers are both User rows, morph type "rider"). */
    protected function notificationsFor(User $user, ?string $type = null)
    {
        return Notification::where('notifiable_type', 'rider')
            ->where('notifiable_id', $user->id)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->get();
    }
}
