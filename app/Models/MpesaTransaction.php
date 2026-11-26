<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MpesaStatus;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MpesaTransaction extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => MpesaStatus::class,
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<MpesaImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(MpesaImport::class);
    }

    public function amount(): Money
    {
        return Money::cents((int) $this->amount_cents);
    }
}
