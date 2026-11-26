<?php

declare(strict_types=1);

namespace App\Models;

use App\Ledger\ImmutableLedgerException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One balanced posting. Append-only: model guards here, and database triggers
 * underneath, both refuse UPDATE and DELETE. Corrections are reversing entries.
 */
class JournalEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw ImmutableLedgerException::forUpdate();
        });
        static::deleting(static function (): never {
            throw ImmutableLedgerException::forDelete();
        });
    }

    protected function casts(): array
    {
        return ['entry_date' => 'date'];
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /** @return BelongsTo<Chama, $this> */
    public function chama(): BelongsTo
    {
        return $this->belongsTo(Chama::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** @return HasOne<JournalEntry, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
