<?php

namespace App\Models\Seller;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerKycReview extends Model
{
    protected $fillable = [
        'submission_id',
        'actor_id',
        'action',
        'from_status',
        'to_status',
        'reason',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(SellerKycSubmission::class, 'submission_id');
    }
}
