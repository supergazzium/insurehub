<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupportCase extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'target_premium' => 'decimal:2',
        'next_action_due' => 'date',
        'status_changed_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function wonCarrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class, 'won_carrier_id');
    }

    public function wonAttachment(): BelongsTo
    {
        return $this->belongsTo(MailAttachment::class, 'won_attachment_id');
    }

    public function convertedPolicy(): BelongsTo
    {
        return $this->belongsTo(Policy::class, 'converted_policy_id');
    }

    public function insurers(): HasMany
    {
        return $this->hasMany(SupportCaseInsurer::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SupportCaseEvent::class);
    }

    public function chases(): HasMany
    {
        return $this->hasMany(SupportCaseChase::class);
    }

    public function threads(): HasMany
    {
        return $this->hasMany(MailThread::class, 'support_case_id');
    }
}
