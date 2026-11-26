<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;

class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory, Notifiable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'joined_on' => 'date',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Chama, $this> */
    public function chama(): BelongsTo
    {
        return $this->belongsTo(Chama::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Loan, $this> */
    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    public function isOfficial(): bool
    {
        return $this->role->isOfficial();
    }

    public function routeNotificationForMail(): ?string
    {
        return $this->email;
    }

    public function routeNotificationForSms(): ?string
    {
        return $this->phone;
    }

    public function routeNotificationForWhatsapp(): ?string
    {
        return $this->phone;
    }

    /** The account reference members put on M-Pesa payments, e.g. CHAMA-012. */
    public function reference(): string
    {
        return 'CHAMA-'.str_pad((string) $this->member_no, 3, '0', STR_PAD_LEFT);
    }
}
