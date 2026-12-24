<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-agent rollup. The single row the card, the ranking table and the redeem
 * eligibility check all read, so those three can never disagree.
 */
class CampaignProgress extends Model
{
    protected $table = 'campaign_progress';

    protected $guarded = ['id'];

    protected $casts = [
        'actual' => 'integer',
        'case_count' => 'integer',
        'premium_satang' => 'integer',
        'achieved' => 'boolean',
        'first_achieved_at' => 'datetime',
        'reached_at' => 'datetime',
        'recalculated_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
