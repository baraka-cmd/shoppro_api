<?php

namespace App\Models\Seller;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerKycDocument extends Model
{
    protected $fillable = [
        'submission_id',
        'document_type',
        'document_path',
        'original_name',
        'mime_type',
        'file_size',
        'document_number_encrypted',
        'version',
        'uploaded_at',
    ];

    protected $hidden = [
        'document_path',
        'document_number_encrypted',
    ];

    protected $casts = [
        'document_number_encrypted' => 'encrypted',
        'file_size' => 'integer',
        'version' => 'integer',
        'uploaded_at' => 'datetime',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(SellerKycSubmission::class, 'submission_id');
    }

    public function maskedDocumentNumber(): ?string
    {
        $number = $this->document_number_encrypted;
        if (!$number) {
            return null;
        }

        $visible = min(4, strlen($number));
        return str_repeat('*', max(0, strlen($number) - $visible))
            . substr($number, -$visible);
    }
}
