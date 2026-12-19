<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Status extends Model
{
    use HasFactory;
    protected $table ="ats_master_statuses";
    protected $fillable = [
        'type',
        'name',
        'short_code'
    ];
}
