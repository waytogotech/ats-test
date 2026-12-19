<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CandidateTag extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_tags';

    protected $fillable = [
        'candidate_id',
        'tag_name',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }
}
