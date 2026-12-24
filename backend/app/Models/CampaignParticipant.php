<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ผู้เข้าร่วม — an agent who pressed เข้าร่วม.
 *
 * `joined_at` is WRITE-ONCE: the spec requires the first join time to be kept
 * even if the button is pressed again (TC-03), and the qualification engine
 * uses it as the hard floor for which jobs count (TC-30). CampaignService
 * never updates it; the unique(campaign_id, agent_id) index makes a duplicate
 * row impossible.
 */
class CampaignParticipant extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'joined_at' => 'datetime',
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
