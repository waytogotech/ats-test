<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class RangeEntity extends Model
{
    use HasFactory;
    protected $table = "ats_master_range_entities";
    protected $fillable = [
        'type',
        'min',
        'max',
    ];
}
