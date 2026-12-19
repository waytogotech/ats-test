<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    use HasFactory;
    protected $table ="ats_master_report";
    protected $fillable =[
        'type', 
        'reason',  
    ];
}
