<?php

namespace App\Http\Controllers\Api\Candidates;

use App\Http\Controllers\Controller;
use App\Services\ResumeParserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class CandidateResumeParserController extends Controller
{
    public function __construct(
        private readonly ResumeParserService $resumeParserService
    ) {
    }

 public function parse(Request $request): JsonResponse
{

    try {

            $validator = Validator::make($request->all(), [
                'resume' => [
    'required',
    'file',
    'max:5120',

    function ($attribute, $value, $fail) {
        $extension = strtolower(
            $value->getClientOriginalExtension()
        );

        if (!in_array($extension, ['pdf', 'doc', 'docx'], true)) {
            $fail('The resume field must be a file of type: pdf, doc, docx.');
            return;
        }

        $mimeType = $value->getMimeType();

      $allowedMimeTypes = [
    'pdf' => [
        'application/pdf',
    ],
    'doc' => [
        'application/msword',
        'application/vnd.ms-word',
        'application/x-ole-storage',
        'application/CDFV2',
        'application/x-cdf',
    ],
    'docx' => [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/octet-stream',
        'application/zip',
    ],
];

        if (!in_array($mimeType, $allowedMimeTypes[$extension], true)) {
            $fail('The resume field must be a file of type: pdf, doc, docx.');
            return;
        }

        if ($extension === 'docx') {
            $zip = new \ZipArchive();

            if ($zip->open($value->getRealPath()) !== true) {
                $fail('The uploaded resume is not a valid DOCX file.');
                return;
            }

            $isValidDocx =
                $zip->locateName('[Content_Types].xml') !== false &&
                $zip->locateName('word/document.xml') !== false;

            $zip->close();

            if (!$isValidDocx) {
                $fail('The uploaded resume is not a valid DOCX file.');
            }
        }
    },
],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => 422,
                    'message' => 'Validation failed.',
                    'data' => [
                        'errors' => $validator->errors(),
                    ],
                ], 422);
            }

            $parsedData = $this->resumeParserService->parse(
                $request->file('resume')
            );

            // Additional candidate form values (single-resume API only).
            $parsedData = (new \App\Services\ResumeCapture\CandidateResumeFormMapper())
                ->map($parsedData);

            return response()->json([
                'status' => 200,
                'message' => 'Resume parsed successfully.',
                'data' => $parsedData,
            ], 200);
        } catch (Throwable $exception) {
            Log::error('Resume parsing failed.', [
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return response()->json([
                'status' => 500,
                'message' => $exception->getMessage(),
                'data' => null,
            ], 500);
        }
    }
}
