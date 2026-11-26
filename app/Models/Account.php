<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AccountType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Account extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['type' => AccountType::class];
    }

    /** @return BelongsTo<Chama, $this> */
    public function chama(): BelongsTo
    {
        return $this->belongsTo(Chama::class);
    }
}
