<?php

namespace App\Models\Job;

use App\Models\Common\City;
use App\Models\Job\JobDetail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JobLocation extends Model
{
    use HasFactory;
    protected $table ="ats_job_locations";
  protected $fillable = [
    'job_basic_detail_id',
    'job_location_id',
];
   
   public function jobBasicDetail()
{
    return $this->belongsTo(JobBasicDetail::class, 'job_basic_detail_id');
}
    public function jobLocation()
    {
        return $this->belongsTo(City::class, 'job_location_id');
    }
}
