<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ResumeImportItem extends Model
{
    use HasFactory;

    protected $table = 'ats_resume_import_items';

    protected $fillable = [
        'batch_id',
        'organization_id',
        'created_by',
        'original_file_name',
        'stored_file_path',
        'file_hash',
        'file_type',
        'file_size',
        'parse_status',
        'classification',
        'parsed_data',
        'accuracy_matched',
        'candidate_email',
        'candidate_mobile',
        'existing_candidate_id',
        'duplicate_item_id',
        'saved_candidate_id',
        'error_message',
        'parsed_at',
        'saved_at',
    ];

    protected $casts = [
        'parsed_data' => 'array',
        'accuracy_matched' => 'integer',
        'parsed_at' => 'datetime',
        'saved_at' => 'datetime',
    ];

    public function batch()
    {
        return $this->belongsTo(ResumeImportBatch::class, 'batch_id');
    }
    
}
