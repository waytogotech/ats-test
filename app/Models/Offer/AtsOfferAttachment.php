<?php

namespace App\Models\Offer;

use Illuminate\Database\Eloquent\Model;

class AtsOfferAttachment extends Model
{
    protected $table = 'ats_offer_attachments';

    protected $fillable = [
        'offer_id',
        'file_name',
        'file_path',
        'file_type',
        'file_size',
    ];

    protected $casts = [
        'offer_id' => 'integer',
        'file_size' => 'integer',
    ];

    public function offer()
    {
        return $this->belongsTo(
            AtsOffer::class,
            'offer_id'
        );
    }
}
