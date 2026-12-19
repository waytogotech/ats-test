<?php

namespace App\Models;

use App\Models\Job\JobBasicDetail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobChecklistRemark extends Model
{
    use HasFactory;
    protected $table="ats_job_checklist_remarks";
    protected $fillable = [
        'ats_job_id',
        'remark',
    ];

    public function basicDetail()
    {
        return $this->belongsTo(JobBasicDetail::class, 'ats_job_id');
    }
}
