<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FaqCategory extends Model
{
    use HasFactory;
    protected $table = 'ats_faq_categories';

    protected $fillable = [
        'name',
        'status_id',
        'created_by_id',
        'created_by_ip',
        'updated_by_id',
        'updated_by_ip',
    ];
}
