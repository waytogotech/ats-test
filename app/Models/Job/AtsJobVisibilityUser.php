<?php

namespace App\Models\Job;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AtsJobVisibilityUser extends Model
{
    protected $table =
        'ats_job_visibility_users';

    protected $fillable = [
        'job_basic_detail_id',
        'user_id',
    ];

    protected $casts = [
        'job_basic_detail_id' =>
            'integer',

        'user_id' =>
            'integer',
    ];

    public function job()
    {
        return $this->belongsTo(
            JobBasicDetail::class,
            'job_basic_detail_id'
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class,
            'user_id'
        );
    }
}
