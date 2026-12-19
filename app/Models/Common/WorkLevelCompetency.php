<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WorkLevelCompetency extends Model
{
    use HasFactory;
    protected $table ="ats_master_work_level_competency";
    protected $fillable = [
        'name'
    ];
}
