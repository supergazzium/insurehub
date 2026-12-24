<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ผู้เห็นการ์ด — one agent allowed to SEE one campaign.
 *
 * Membership here grants visibility only. The agent still has to press
 * เข้าร่วม to get a CampaignParticipant row; without one they have no
 * performance, no rank and no redeem rights.
 */
class CampaignAudience extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'added_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }
}
