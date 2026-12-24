<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CampaignRedemptionEvent extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'meta' => 'array',
    ];

    public function redemption(): BelongsTo
    {
        return $this->belongsTo(CampaignRedemption::class, 'campaign_redemption_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
