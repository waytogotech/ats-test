<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class State extends Model
{
    use HasFactory;
    protected $table ="ats_master_states";

    protected $fillable = [
        'country_id',
        'state_name',
    ];
}
