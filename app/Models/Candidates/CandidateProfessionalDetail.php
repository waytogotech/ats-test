<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CandidateProfessionalDetail extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_professional_details';

    protected $fillable = [
        'candidate_id',
        'current_job_title',
        'current_company',
        'total_experience',
        'relevant_experience',
        'highest_education',
        'expected_ctc',
        'expected_ctc_currency',
        'expected_ctc_unit',
        'preferred_location',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }
}
