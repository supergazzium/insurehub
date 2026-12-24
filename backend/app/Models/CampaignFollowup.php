<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged follow-up call on a campaign. Append-only — a call that happened
 * is a fact, so rows are never edited or deleted.
 */
class CampaignFollowup extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'next_call_at' => 'datetime',
        'actual_at_call' => 'integer',
        'target_at_call' => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
