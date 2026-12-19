<?php

namespace App\Models\Offer;

use Illuminate\Database\Eloquent\Model;

class AtsOfferCompensationComponent extends Model
{
    protected $table = 'ats_offer_compensation_components';

    protected $fillable = [
        'offer_id',
        'component_name',
        'annual_amount',
        'monthly_amount',
        'is_taxable',
    ];

    protected $casts = [
        'offer_id' => 'integer',
        'annual_amount' => 'decimal:2',
        'monthly_amount' => 'decimal:2',
        'is_taxable' => 'boolean',
    ];

    public function offer()
    {
        return $this->belongsTo(
            AtsOffer::class,
            'offer_id'
        );
    }
}
