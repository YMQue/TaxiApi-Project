<?php

namespace App\Http\Controllers\Api\Driver;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Wallet;
use App\Models\WithdrawalRequest;
use App\Repositories\Contracts\Admin\SettingRepositoryInterface;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DriverWalletController extends Controller
{
    use ApiResponse;

    public function __construct(private WalletService $walletService) {}

    public function wallet(Request $request): JsonResponse
    {

        $wallet = $this->walletService->getBalance($request->user()->id, 'driver');

        return $this->success('Wallet balance', $wallet);
    }

    public function transactions(Request $request): JsonResponse
    {

        $transactions = $this->walletService->getTransactions($request->user()->id, 'driver');

        return $this->success('Wallet transactions', $transactions);
    }

    public function Withdraw(Request $request, SettingRepositoryInterface $settings): JsonResponse
    {
        $min = $settings->get('min_withdrawal_amount', 50);

        $data = $request->validate([
            'amount'         => ['required', 'numeric', "min:$min"],
            'bank_name'      => ['required', 'string'],
            'account_number' => ['required', 'string'],
            'iban'           => ['required', 'string'],
        ], [
            'amount.min' => "The minimum withdrawal amount is {$min}.",
        ]);

        $user   = $request->user();
        $driver = $user->driver;

        $withdraw = DB::transaction(function () use ($data, $user, $driver) {
        // 1) اقفل صف المحفظة أولاً: الطلبين المتزامنين بيتسلسلوا
        $this->walletService->getWallet($user->id, 'driver');
        Wallet::where('user_id', $user->id)
            ->where('user_type', 'driver')
            ->lockForUpdate()
            ->first();

            // 2) فحص الطلب المعلّق صار آمن (بعد القفل)
        if (WithdrawalRequest::where('driver_id', $driver->id)->where('status', 'pending')->exists()) {
            throw new BusinessRuleException('You already have a pending withdrawal request.', 409);
        }

        $withdraw = WithdrawalRequest::create([
            'driver_id'      => $driver->id,
            'amount'         => $data['amount'],
            'method'         => 'debit',
            'bank_name'      => $data['bank_name'],
            'account_number' => $data['account_number'],
            'iban'           => $data['iban'],
            'status'         => 'pending',
        ]);

        // 3) احجز المبلغ: بيرمي "Insufficient" لو الرصيد ما بيكفي،
        //    وبيرجّع الـ create تلقائياً (rollback)
        $this->walletService->debit(
            $user->id,
            $data['amount'],
            'driver',
            "Withdrawal request #{$withdraw->id} (held)",
            $withdraw,
            'withdrawal_hold',
        );

        return $withdraw;
    });

        return $this->success('Waiting for Admin', $withdraw, 201);
    }

    public function cancelWithdrawal(Request $request, int $id): JsonResponse
{
    $user   = $request->user();
    $driver = $user->driver;

    $withdrawal = DB::transaction(function () use ($id, $user, $driver) {
        // القفل على صف الطلب: لو الأدمن عم يوافق/يرفض بنفس اللحظة بيتسلسلوا
        $Withdrawal = WithdrawalRequest::whereKey($id)
            ->where('driver_id', $driver->id)   // ملكية الطلب
            ->lockForUpdate()
            ->first();

        if (! $Withdrawal) {
            throw new BusinessRuleException('Withdrawal request not found.', 404);
        }

        if ($Withdrawal->status !== 'pending') {
            throw new BusinessRuleException('This withdrawal request can no longer be cancelled.', 409);
        }

        $this->walletService->credit(
            $user->id,
            $Withdrawal->amount,
            'driver',
            "Refund for cancelled withdrawal #{$Withdrawal->id}",
            $Withdrawal,
            'withdrawal_refund',
        );

        $Withdrawal->update([
            'status'       => 'cancelled',
            'processed_at' => now(),
        ]);

        return $Withdrawal;
    });

    return $this->success('Withdrawal request cancelled.', $withdrawal);
}

    public function withdraw_status(Request $request): JsonResponse
    {
        $driver = $request->user()->driver;

        $latestRequest = WithdrawalRequest::where('driver_id', $driver->id)
            ->latest('id')
            ->first();

        return $this->success('Latest withdrawal request status', $latestRequest);
    }


    }