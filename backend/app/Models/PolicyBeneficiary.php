<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PolicyBeneficiary extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }
}
