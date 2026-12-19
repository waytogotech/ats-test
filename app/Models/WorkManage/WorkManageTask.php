<?php

namespace App\Models\WorkManage;

use App\Models\Job\JobBasicDetail;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class WorkManageTask extends Model
{
    protected $table = 'ats_work_manage_tasks';

    protected $fillable = [
        'organization_id',
        'user_id',
        'job_source',
        'job_id',
        'external_job_id',
        'task_date',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'user_id' => 'integer',
        'job_id' => 'integer',
        'external_job_id' => 'integer',
        'task_date' => 'date:Y-m-d',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function candidates()
    {
        return $this->hasMany(
            WorkManageTaskCandidate::class,
            'work_manage_task_id'
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_id'
        );
    }

    public function creator()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}