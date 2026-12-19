<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\DB;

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

        // New fields
        'variable_pay',
        'compensation_benefits',
        'other_benefits',
        'performance_ratings',
        'reason_for_job_change',
        'previous_experience_details',
    ];

    protected $casts = [
        'variable_pay' => 'decimal:2',
        'compensation_benefits' => 'array',
        'performance_ratings' => 'array',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }

    public function getCompensationBenefitDetailsAttribute(): array
    {
        $benefitIds = $this->compensation_benefits ?? [];

        if (empty($benefitIds)) {
            return [];
        }

        $benefits = DB::table('ats_master_entities')
            ->where('type', 'compensation_benefits')
            ->whereIn('id', $benefitIds)
            ->select([
                'id',
                'name',
                'short_code',
            ])
            ->get()
            ->keyBy('id');

        return collect($benefitIds)
            ->map(fn ($id) => $benefits->get($id))
            ->filter()
            ->values()
            ->toArray();
    }
}