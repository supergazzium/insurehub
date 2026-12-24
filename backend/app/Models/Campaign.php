<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\CampaignStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Campaign extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'unlimited' => 'boolean',
        'quota' => 'integer',
        'reserved_count' => 'integer',
        'pieces_per_slot' => 'integer',
        'start_date' => 'date',
        'end_date' => 'date',
        'target_cases' => 'integer',
        'target_premium_satang' => 'integer',
        'status_changed_at' => 'datetime',
        'cutoff_at' => 'datetime',
        'finalized_at' => 'datetime',
        'terminated_at' => 'datetime',
        'approved_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'campaign_products')->withTimestamps();
    }

    public function campaignProducts(): HasMany
    {
        return $this->hasMany(CampaignProduct::class);
    }

    /** ผู้เห็นการ์ด — visibility only. Does NOT imply participation. */
    public function audiences(): HasMany
    {
        return $this->hasMany(CampaignAudience::class);
    }

    /** ผู้เข้าร่วม — agents who pressed เข้าร่วม themselves. */
    public function participants(): HasMany
    {
        return $this->hasMany(CampaignParticipant::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CampaignEvent::class);
    }

    /**
     * Midnight starting the day AFTER end_date, in Asia/Bangkok — the spec's
     * `end_exclusive`. Derived, never stored, so it can't drift from end_date.
     */
    public function endExclusive(): ?\Illuminate\Support\Carbon
    {
        if ($this->end_date === null) {
            return null;
        }

        return \Illuminate\Support\Carbon::parse(
            $this->end_date->toDateString(),
            'Asia/Bangkok',
        )->addDay()->startOfDay();
    }

    /** Is this campaign currently visible to its audience? */
    public function isAgentVisible(): bool
    {
        return in_array((string) $this->status, CampaignStatus::AGENT_VISIBLE, true);
    }

    /**
     * Remaining reward slots, or null when unlimited. Kept distinct from
     * "how much is left to reach the target" — the spec calls out that the
     * card must not conflate the two.
     */
    public function remainingQuota(): ?int
    {
        if ($this->unlimited) {
            return null;
        }

        return max(0, (int) $this->quota - (int) $this->reserved_count);
    }
}
