<?php

namespace App\Services\Approval;

use App\Models\Approval\AtsEmailApprovalBatchItem;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Services\Candidates\CandidateJobTrackerService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class WorkassistEmailResumeService
{
    // This is the exact S3 origin returned by the Workassist details API.
    private const RESUME_HOST = 'wa-global-assets.s3.ap-south-1.amazonaws.com';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const PREFIX = 'workassist-email-resumes/';

    // An internal storage reference, never a public storage URL.
    private const SCHEME = 'ats-private://';

    private function missing(string $message): ValidationException
    {
        return ValidationException::withMessages(['resume' => $message]);
    }

    public function prepare(CandidatePipelineMapping $mapping): string
    {
        $organizationId = (int) $mapping->pipeline?->organization_id;
        $candidateId = (int) $mapping->external_candidate_id;

        if (
            $mapping->candidate_source !== 'workassist_candidate'
            || $mapping->candidate_id !== null
            || $organizationId < 1
            || $candidateId < 1
        ) {
            throw $this->missing('Invalid Workassist resume context.');
        }

        // Reuse the same validated copy within this mapping's operation.
        static $prepared = null;
        $prepared ??= new \WeakMap;

        if (isset($prepared[$mapping])) {
            $path = substr($prepared[$mapping], strlen(self::SCHEME));
            if (Storage::disk('local')->exists($path)) {
                return $prepared[$mapping];
            }
        }

        $profile = app(CandidateJobTrackerService::class)
            ->getWorkassistEmailProfile($mapping);

        $resume = data_get($profile, 'resume');
        $url = data_get($resume, 'resume');

        if (
            ! is_array($resume)
            || (int) data_get($resume, 'job_seeker_id') !== $candidateId
            || ! is_string($url)
            || $url === ''
        ) {
            throw $this->missing('Workassist candidate resume is missing.');
        }

        $parts = parse_url($url);
        $key = is_array($parts) ? ($parts['path'] ?? '') : '';

        // No arbitrary URL, user credentials, alternate ports, traversal,
        // or redirects; the URL is taken only from the authenticated API.
        if (
            ! is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || strtolower($parts['host'] ?? '') !== self::RESUME_HOST
            || isset($parts['user'], $parts['pass'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || ! preg_match('~^/resumes/[A-Za-z0-9_-]+[.](pdf|doc|docx)$~iD', $key)
        ) {
            throw $this->missing('Workassist resume URL is not allowed.');
        }

        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));

        try {
            $deadline = microtime(true) + 25;
            $response = Http::connectTimeout(5)
                ->timeout(20)
                ->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                    'read_timeout' => 10,
                ])
                ->get($url);

            $stream = $response->toPsrResponse()->getBody();

            try {
                if ($response->status() !== 200) {
                    throw $this->missing('Unable to retrieve Workassist resume.');
                }

                $length = $response->header('Content-Length');
                if ($length !== '' && is_numeric($length) && (int) $length > self::MAX_BYTES) {
                    throw $this->missing('Workassist resume exceeds 5 MB.');
                }

                $body = '';
                while (! $stream->eof()) {
                    if (microtime(true) > $deadline) {
                        throw $this->missing('Workassist resume download timed out.');
                    }
                    $chunk = $stream->read(65536);
                    if ($chunk === '' && ! $stream->eof()) {
                        throw $this->missing('Workassist resume download was incomplete.');
                    }

                    $body .= $chunk;
                    if (strlen($body) > self::MAX_BYTES) {
                        throw $this->missing('Workassist resume exceeds 5 MB.');
                    }
                }
            } finally {
                $stream->close();
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Do not expose private URL/query strings or raw HTTP exceptions.
            throw $this->missing('Unable to retrieve Workassist resume. Please try again.');
        }

        if ($body === '' || ! $this->validDocument($body, $extension)) {
            throw $this->missing('Invalid Workassist resume file type or content.');
        }

        $path = self::PREFIX.$organizationId.'/'.$candidateId.'/'
            .hash('sha256', $body).'.'.$extension;

        $disk = Storage::disk('local');
        $temporary = $path.'.'.Str::random(24).'.tmp';

        try {
            if (! $disk->exists($path)) {
                if (! $disk->put($temporary, $body, ['visibility' => 'private'])) {
                    throw $this->missing('Unable to store Workassist resume.');
                }

                // Immutable, content-addressed copy: old emailed links
                // continue to refer to the same attachment version.
                if (! $disk->move($temporary, $path) && ! $disk->exists($path)) {
                    throw $this->missing('Unable to store Workassist resume.');
                }
            }

            if (! $disk->exists($path) || $disk->size($path) !== strlen($body)) {
                throw $this->missing('Stored Workassist resume is incomplete.');
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->missing('Unable to store Workassist resume.');
        } finally {
            try {
                if ($disk->exists($temporary)) {
                    $disk->delete($temporary);
                }
            } catch (Throwable $e) {
                // A temporary cleanup failure must not replace a validation error.
            }
        }

        return $prepared[$mapping] = self::SCHEME.$path;
    }

    private function validDocument(string $body, string $extension): bool
    {
        if (! class_exists(\finfo::class)) {
            return false;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);

        if ($extension === 'pdf') {
            return $mime === 'application/pdf'
                && str_starts_with($body, '%PDF-');
        }

        if ($extension === 'doc') {
            return in_array($mime, [
                'application/msword',
                'application/x-ole-storage',
                'application/vnd.ms-office',
                'application/CDFV2',
            ], true) && str_starts_with($body, hex2bin('D0CF11E0A1B11AE1'));
        }

        if ($extension !== 'docx' || ! class_exists(\ZipArchive::class)) {
            return false;
        }

        if (! in_array($mime, [
            'application/zip',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ], true) || ! str_starts_with($body, "PK\x03\x04")) {
            return false;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'ats_wa_cv_');
        if ($temporary === false) {
            return false;
        }

        $zip = new \ZipArchive;
        $opened = false;

        try {
            if (file_put_contents($temporary, $body) !== strlen($body)) {
                return false;
            }
            $opened = $zip->open($temporary, \ZipArchive::RDONLY) === true;

            // Do not extract or decompress arbitrary archive entries.
            return $opened
                && $zip->locateName('[Content_Types].xml') !== false
                && $zip->locateName('word/document.xml') !== false
                && $zip->locateName('word/vbaProject.bin') === false;
        } finally {
            if ($opened) {
                $zip->close();
            }
            @unlink($temporary);
        }
    }

    public function pathForItem(
        AtsEmailApprovalBatchItem $item,
        int $organizationId
    ): string {
        $candidateId = (int) $item->external_candidate_id;
        $reference = (string) $item->resume_url;

        $prefix = self::SCHEME.self::PREFIX.$organizationId.'/'.$candidateId.'/';

        if (
            $organizationId < 1
            || $candidateId < 1
            || $item->candidate_source !== 'workassist_candidate'
            || $item->candidate_id !== null
            || ! str_starts_with($reference, $prefix)
            || ! preg_match('/^[a-f0-9]{64}[.](pdf|doc|docx)$/D', substr($reference, strlen($prefix)))
        ) {
            throw $this->missing('Invalid Workassist resume path.');
        }

        $path = substr($reference, strlen(self::SCHEME));

        if (! Storage::disk('local')->exists($path)) {
            throw $this->missing('Workassist resume file is missing.');
        }

        return $path;
    }

    public function fileNameForItem(
        AtsEmailApprovalBatchItem $item,
        string $path
    ): string {
        return 'Candidate_WA_'.(int) $item->external_candidate_id
            .'_CV.'.strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    public function responseForItem(
        AtsEmailApprovalBatchItem $item,
        int $organizationId,
        array $headers = []
    ) {
        $path = $this->pathForItem($item, $organizationId);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = match ($extension) {
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        };
        $headers = array_merge($headers, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('local');

        $fileName = $this->fileNameForItem($item, $path);

        return $extension === 'pdf'
            ? $disk->response($path, $fileName, $headers, 'inline')
            : $disk->download($path, $fileName, $headers);
    }
}
