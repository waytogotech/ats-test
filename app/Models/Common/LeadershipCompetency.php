<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeadershipCompetency extends Model
{
    use HasFactory;
    protected $table ="ats_master_leadership_competencies";
    protected $fillable = [
        'work_level_competency_id',
        'name',
        'slug'
    ];
}
