<?php

namespace App\Models\Common;

use App\Models\Common\ScreeningOption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ScreeningQuestion extends Model
{
    use HasFactory;
    protected $table ="ats_master_screening_questions";
    protected $fillable = ['industry_id','question', 'type'];
    
    public function industry()
    {
        return $this->belongsTo(Entity::class, 'industry_id');
    }
    public function options()
    {
        return $this->hasMany(ScreeningOption::class, 'question_id');
    }
}
