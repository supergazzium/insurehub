<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class PolicyRider extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
