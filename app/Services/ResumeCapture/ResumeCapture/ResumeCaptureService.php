<?php

namespace App\Services\ResumeCapture;

final class ResumeCaptureService
{
    public function captureEmployment(string $text): array
    {
        $sections = (new ResumeSectionDetector())->employmentSections($text);

        return (new EmploymentHistoryExtractor())->extract($sections);
    }
}
