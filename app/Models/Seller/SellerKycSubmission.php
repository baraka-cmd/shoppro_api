<?php

namespace App\Models\Seller;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SellerKycSubmission extends Model
{
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_CORRECTION_REQUESTED = 'correction_requested';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'seller_id',
        'supersedes_id',
        'reference',
        'version',
        'identity_type',
        'status',
        'seller_notes',
        'decision_reason',
        'internal_notes',
        'claimed_by',
        'claimed_at',
        'reviewed_by',
        'reviewed_at',
        'submitted_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'claimed_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SellerKycDocument::class, 'submission_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(SellerKycReview::class, 'submission_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }
}
