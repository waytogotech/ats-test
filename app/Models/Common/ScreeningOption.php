<?php

namespace App\Models\Common;

use Illuminate\Database\Eloquent\Model;
use App\Models\Common\ScreeningQuestion;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ScreeningOption extends Model
{
    use HasFactory;
    protected $table ="ats_master_screening_options";
    protected $fillable = ['question_id', 'option'];

    public function question()
    {
        return $this->belongsTo(ScreeningQuestion::class, 'question_id');
    }
}
