<?php

namespace App\Models\Offer;

use Illuminate\Database\Eloquent\Model;

class AtsOfferLetterTemplate extends Model
{
    protected $table = 'ats_offer_letter_templates';

    protected $fillable = [
        'name',
        'content',
    ];

    public function offers()
    {
        return $this->hasMany(
            AtsOffer::class,
            'offer_letter_template_id'
        );
    }
}
