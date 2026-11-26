<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SwapStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MgrSwapRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => SwapStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<MgrSlot, $this> */
    public function slot(): BelongsTo
    {
        return $this->belongsTo(MgrSlot::class, 'slot_id');
    }

    /** @return BelongsTo<MgrSlot, $this> */
    public function withSlot(): BelongsTo
    {
        return $this->belongsTo(MgrSlot::class, 'with_slot_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'requested_by');
    }
}
