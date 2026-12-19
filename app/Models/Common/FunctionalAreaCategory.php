<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FunctionalAreaCategory extends Model
{
    use HasFactory;
    protected $table ="ats_master_functional_area_categories";
    protected $fillable = [
        'name'
    ];
}
