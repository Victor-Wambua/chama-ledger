<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentRequestStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => PaymentRequestStatus::class,
            'gateway_flags' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<MpesaTransaction, $this> */
    public function mpesaTransaction(): BelongsTo
    {
        return $this->belongsTo(MpesaTransaction::class);
    }

    public function amount(): Money
    {
        return Money::cents((int) $this->amount_cents);
    }

    /**
     * Requests worth asking the gateway about: the ones still pending, and ones it called timed out
     * recently (a late success can still turn up, and then goes to review, never to the books).
     *
     * @param  Builder<PaymentRequest>  $query
     * @return Builder<PaymentRequest>
     */
    public function scopeWatched(Builder $query, int $lateMinutes = 30): Builder
    {
        return $query->where(function (Builder $q) use ($lateMinutes): void {
            $q->where('status', PaymentRequestStatus::Pending->value)
                ->orWhere(function (Builder $q) use ($lateMinutes): void {
                    $q->where('status', PaymentRequestStatus::Failed->value)
                        ->where('gateway_status', 'timed_out')
                        ->where('updated_at', '>=', now()->subMinutes($lateMinutes));
                });
        });
    }
}
