<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One agent's reward request for one campaign.
 *
 * `queue_no` is the order the server accepted the request under lock — not the
 * time the target was reached and not the performance rank.
 */
class CampaignRedemption extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'queue_no' => 'integer',
        'pieces' => 'integer',
        'actual_at_request' => 'integer',
        'target_at_request' => 'integer',
        'requested_at' => 'datetime',
        'verified_at' => 'datetime',
        'held_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CampaignRedemptionEvent::class);
    }
}
