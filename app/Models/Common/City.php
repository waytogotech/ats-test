<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class City extends Model
{
    use HasFactory;
    protected $table ="ats_master_cities";
    protected $fillable = [
        'country_id',
        'state_id',
        'city_name',
    ]; 
     public function state()
    {
        return $this->belongsTo(State::class, 'state_id');
    }
    
}
