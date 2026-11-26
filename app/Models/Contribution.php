<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ContributionKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Contribution extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => ContributionKind::class,
            'paid_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<Contribution>  $query
     * @return Builder<Contribution>
     */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
