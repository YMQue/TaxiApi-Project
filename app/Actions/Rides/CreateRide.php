<?php

namespace App\Actions\Rides;

use App\Enums\RideStatus;
use App\Exceptions\PromoCodeException;
use App\Models\Ride;
use App\Repositories\Contracts\RideRepositoryInterface;
use App\Services\PromoCodeService;
use App\Services\Rides\FareCalculator;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateRide
{
    public function __construct(
        private RideRepositoryInterface $rides,
        private FareCalculator $fares,
        private PromoCodeService $promos,
        private WalletService $wallet,
    ) {}

    public function execute(int $riderId, array $data): Ride
    {
        if ($this->rides->riderHasActiveRide($riderId)) {
            throw ValidationException::withMessages([
                'ride' => 'You already have an active ride. Please complete or cancel it before requesting a new one.',
            ]);
        }

        $estimate = collect($this->fares->estimate($data))
            ->firstWhere('car_type_id', $data['car_type_id']);

        if (! $estimate) {
            throw ValidationException::withMessages([
                'car_type_id' => 'Selected car type is not available for this trip.',
            ]);
        }

        // ---- promo ----
        $promoCodeId = null;
        $discount    = 0.0;

        if (! empty($data['promo_code'])) {
            try {
                $promo = $this->promos->validate($data['promo_code'], $riderId, (float) $estimate['estimated_fare']);
            } catch (PromoCodeException $e) {
                throw ValidationException::withMessages(['promo_code' => $e->getMessage()]);
            }

            $promoCodeId = $promo['promo_code_id'];
            $discount    = $promo['discount'];
        }

        // early check only: the final balance check (with cash fallback) happens in CompleteRide
        if ($data['payment_method'] === 'wallet') {
            $amountToPay = (float) $estimate['estimated_fare'] - $discount;
            $balance     = $this->wallet->getBalance($riderId, 'rider')['balance'];

            if ($balance < $amountToPay) {
                throw ValidationException::withMessages([
                    'method' => 'Insufficient wallet balance for this ride.',
                ]);
            }
        }

        return DB::transaction(function () use ($riderId, $data, $estimate, $promoCodeId) {
            $ride = $this->rides->create([
                'rider_id'       => $riderId,
                'car_type_id'    => $data['car_type_id'],
                'promo_code_id'  => $promoCodeId,
                'status'         => RideStatus::Searching,

                'pickup_lat'     => $data['pickup_lat'],
                'pickup_lng'     => $data['pickup_lng'],
                'pickup_address' => $data['pickup_address'] ?? null,

                'drop_lat'       => $data['drop_lat'],
                'drop_lng'       => $data['drop_lng'],
                'drop_address'   => $data['drop_address'] ?? null,

                'estimated_fare' => $estimate['estimated_fare'],
                'payment_method' => $data['payment_method'],
            ]);

            $this->rides->logStatus($ride->id, RideStatus::Searching, 'system', 'Ride created');

            return $ride;
        });
    }
}
