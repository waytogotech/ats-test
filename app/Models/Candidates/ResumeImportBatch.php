<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResumeImportBatch extends Model
{
    use HasFactory;

    protected $table = 'ats_resume_import_batches';

    protected $fillable = [
        'organization_id',
        'created_by',
        'batch_uuid',
        'status',
        'total_resumes',
        'processed_resumes',
        'ready_resumes',
        'error_resumes',
        'existing_resumes',
        'duplicate_resumes',
        'skipped_resumes',
        'saved_resumes',
        'started_at',
        'completed_at',
        'save_started_at',
        'save_completed_at',
        'failure_message',
        'expected_resumes',
'upload_completed_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'save_started_at' => 'datetime',
        'save_completed_at' => 'datetime',
        'expected_resumes' => 'integer',
    'upload_completed_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(ResumeImportItem::class, 'batch_id');
    }
}
