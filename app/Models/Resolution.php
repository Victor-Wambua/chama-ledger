<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ResolutionOutcome;
use Illuminate\Database\Eloquent\Model;

class Resolution extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['outcome' => ResolutionOutcome::class];
    }
}
