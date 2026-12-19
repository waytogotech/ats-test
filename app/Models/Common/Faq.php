<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Common\FaqCategory;

class Faq extends Model
{
    use HasFactory;
    protected $table = 'ats_faqs';

    protected $fillable = [
        'user_type',
        'faq_category_id',
        'question',
        'answer',
        'status_id',
        'created_by_id',
        'created_by_ip',
        'updated_by_id',
        'updated_by_ip',
    ];
    
    public function category()
    {
       return $this->belongsTo(FaqCategory::class, 'faq_category_id');
    }

}
