<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CandidatePreviousExperience extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_previous_experiences';

    protected $fillable = [
        'candidate_id',
        'company_name',
        'job_title',
        'experience',
    ];

    public function candidate()
    {
        return $this->belongsTo(
            Candidate::class,
            'candidate_id'
        );
    }
}
