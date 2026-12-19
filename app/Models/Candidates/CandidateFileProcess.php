<?php

namespace App\Models\Candidates;

use App\Models\AtsCommon\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CandidateFileProcess extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_file_processes';

    protected $fillable = [
        'organization_id',
        'created_by',
        'type',
        'status',
        'original_file_name',
        'file_hash',
        'filter_hash',
        'stored_file_path',
        'output_file_path',
        'total_rows',
        'processed_rows',
        'success_rows',
        'failed_rows',
        'requested_rows',
        'start_offset',
        'end_offset',
        'filters',
        'errors',
        'failure_message',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'created_by' => 'integer',
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'success_rows' => 'integer',
        'failed_rows' => 'integer',
        'requested_rows' => 'integer',
        'start_offset' => 'integer',
        'end_offset' => 'integer',
        'filters' => 'array',
        'errors' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function organization()
    {
        return $this->belongsTo(
            Organization::class,
            'organization_id'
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
