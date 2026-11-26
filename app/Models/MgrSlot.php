<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SlotStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MgrSlot extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => SlotStatus::class,
            'payout_month' => 'date',
            'paid_on' => 'date',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
