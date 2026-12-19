<?php

namespace App\Models\Candidates;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class CandidateResume extends Model
{
    use HasFactory;

    protected $table = 'ats_candidate_resumes';

    protected $fillable = [
        'candidate_id',
        'file_name',
        'file_path',
        'file_type',
        'file_size',
        'is_ai_parsed',
        'ai_parse_status',
        'ai_confidence',
        'ai_summary',
    ];

    protected $casts = [
        'is_ai_parsed' => 'boolean',
    ];

    public function candidate()
    {
        return $this->belongsTo(Candidate::class, 'candidate_id');
    }
    public function setFilePathAttribute($value): void
{
    if ($value === null || trim((string) $value) === '') {
        $this->attributes['file_path'] = $value;
        return;
    }

    $path = trim((string) $value);

    $baseUrl = rtrim(config('app.url'), '/');

    // Remove repeated application URLs.
    while (
        $baseUrl !== '' &&
        str_starts_with($path, $baseUrl . '/')
    ) {
        $path = substr($path, strlen($baseUrl) + 1);
    }

    // Preserve other absolute URLs.
    if (preg_match('#^https?://#i', $path)) {
        $this->attributes['file_path'] = $path;
        return;
    }

    $path = ltrim($path, '/');

    // Remove repeated storage prefixes.
    while (str_starts_with($path, 'storage/')) {
        $path = substr($path, strlen('storage/'));
    }

    $this->attributes['file_path'] =
        $baseUrl . '/storage/' . $path;
}
}
