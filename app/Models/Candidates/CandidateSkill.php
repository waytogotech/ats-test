<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CandidateSkill extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_skills';

    protected $fillable = [
        'candidate_id',
        'skill_name',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }
}
