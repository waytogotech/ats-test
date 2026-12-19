<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FunctionalArea extends Model
{
    use HasFactory;
    protected $table ="ats_master_functional_areas";
    protected $fillable = [
        'category_id',
        'name'
    ];
}
