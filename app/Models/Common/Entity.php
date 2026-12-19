<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Entity extends Model
{
    use HasFactory;
    protected $table ="ats_master_entities";
    protected $fillable =[
        'type', 
        'name', 
        'short_code', 
    ];
}
