<?php

namespace App\Models\Job;

use App\Models\Common\Entity;
use App\Models\Job\JobDetail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobPreferredShift extends Model
{
    use HasFactory;
    protected $table ="ats_job_preferred_shifts";
   protected $fillable = [
    'job_primary_responsibility_detail_id',
    'preferred_shift_id',
];
    
    public function primaryResponsibilityDetail()
{
    return $this->belongsTo(JobPrimaryResponsibilityDetail::class, 'job_primary_responsibility_detail_id');
}
    public function preferredShift()
    {
        return $this->belongsTo(Entity::class, 'preffered_shift_id');
    }
}
