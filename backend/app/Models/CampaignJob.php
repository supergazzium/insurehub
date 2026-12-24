<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One (campaign, policy) verdict. Rows with eligible=false are kept on purpose
 * — `reason` is what lets the jobs screen explain a total rather than assert it.
 */
class CampaignJob extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'eligible' => 'boolean',
        'gross_satang' => 'integer',
        'basis_date' => 'date',
        'snapshot' => 'array',
        'evaluated_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
