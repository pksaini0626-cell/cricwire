<?php

namespace App\Services;

use App\Models\CricGemTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CricGemRewardService
{
    public function __construct(
        protected CricGemsService $cricGemsService
    ) {}

    /**
     * Atomically credit CricGems to a user and record a double-entry ledger transaction.
     */
    public function creditGems(User $user, int $amount, string $type, string $description, ?array $meta = null): bool
    {
        if ($amount <= 0) {
            return false;
        }

        $refType = isset($meta['reference_type']) ? (string) $meta['reference_type'] : null;
        $refId = isset($meta['reference_id']) ? (int) $meta['reference_id'] : null;

        $this->cricGemsService->credit($user, $amount, $type, $description, $refType, $refId);

        return true;
    }

    /**
     * Atomically deduct CricGems from a user (floored at 0) and record a reversal transaction.
     */
    public function debitGems(User $user, int $amount, string $type, string $description, ?array $meta = null): bool
    {
        if ($amount <= 0) {
            return false;
        }

        $refType = isset($meta['reference_type']) ? (string) $meta['reference_type'] : null;
        $refId = isset($meta['reference_id']) ? (int) $meta['reference_id'] : null;

        return DB::transaction(function () use ($user, $amount, $type, $description, $refType, $refId) {
            $lockedUser = User::where('id', $user->id)->lockForUpdate()->first();
            if (!$lockedUser) {
                return false;
            }

            $current = (int) $lockedUser->cric_gems;
            if ($current <= 0) {
                return false;
            }

            $deduct = min($amount, $current);
            $newBalance = $current - $deduct;
            $lockedUser->cric_gems = $newBalance;
            $lockedUser->save();

            CricGemTransaction::create([
                'user_id' => $lockedUser->id,
                'type' => $type,
                'amount' => -$deduct,
                'balance_after' => $newBalance,
                'description' => $description,
                'reference_type' => $refType,
                'reference_id' => $refId,
            ]);

            $user->cric_gems = $newBalance;

            return true;
        });
    }
}
