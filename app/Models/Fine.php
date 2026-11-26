<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FineKind;
use App\Enums\FineStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Fine extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => FineKind::class,
            'status' => FineStatus::class,
            'imposed_on' => 'date',
            'waived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function outstanding(): Money
    {
        if ($this->status === FineStatus::Waived) {
            return Money::zero();
        }

        return Money::cents((int) $this->amount_cents - (int) $this->paid_cents);
    }
}
