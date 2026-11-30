<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TossPrediction extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_WON = 'won';
    public const STATUS_LOST = 'lost';
    public const STATUS_REFUNDED = 'refunded';

    public const ALLOWED_ENTRY_TIERS = [5, 50, 100, 200, 500];

    protected $fillable = [
        'user_id',
        'match_id',
        'match_title',
        'match_format',
        'team_a',
        'team_b',
        'predicted_team',
        'actual_toss_winner',
        'toss_decision_text',
        'entry_gems',
        'payout_gems',
        'status',
        'match_starts_at',
        'locks_at',
        'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_gems' => 'integer',
            'payout_gems' => 'integer',
            'match_starts_at' => 'datetime',
            'locks_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isBeforeLock(): bool
    {
        if (!$this->locks_at) {
            return false;
        }

        return Carbon::now('Asia/Kolkata')->lt(
            $this->locks_at->copy()->timezone('Asia/Kolkata')
        );
    }
}
