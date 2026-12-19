<?php

namespace App\Services\ResumeParsing;

class ResumeEducationNormalizerService
{
    public function highest(string $text): ?string
    {
        $degrees = [
            100 => [
                '/\b(?:ph\.?\s?d|doctorate|doctor of philosophy)\b/i' => 'PhD',
            ],
            90 => [
                '/\b(?:m\.?\s?tech|master of technology)\b/i' => 'M.Tech',
                '/\b(?:m\.?\s?e|master of engineering)\b/i' => 'M.E',
                '/\b(?:mba|master of business administration)\b/i' => 'MBA',
                '/\b(?:mca|master of computer applications?)\b/i' => 'MCA',
                '/\b(?:m\.?\s?sc|master of science)\b/i' => 'M.Sc',
                '/\b(?:m\.?\s?com|master of commerce)\b/i' => 'M.Com',
                '/\b(?:m\.?\s?a|master of arts)\b/i' => 'M.A',
                '/\b(?:llm|master of laws?)\b/i' => 'LLM',
            ],
            80 => [
                '/\b(?:b\.?\s?tech|btech|bachelor of technology)\b/i' => 'B.Tech',
                '/\b(?:b\.?\s?e|bachelor of engineering)\b/i' => 'B.E',
                '/\b(?:bca|bachelor of computer applications?)\b/i' => 'BCA',
                '/\b(?:bba|bachelor of business administration)\b/i' => 'BBA',
                '/\b(?:b\.?\s?sc|bsc|bachelor of science)\b/i' => 'B.Sc',
                '/\b(?:b\.?\s?com|bcom|bachelor of commerce)\b/i' => 'B.Com',
                '/\b(?:b\.?\s?a|bachelor of arts)\b/i' => 'B.A',
                '/\b(?:llb|bachelor of laws?)\b/i' => 'LLB',
            ],
            70 => [
                '/\bdiploma\b/i' => 'Diploma',
            ],
            20 => [
                '/\b(?:12th|xii|higher secondary|hsc|intermediate)\b/i' => '12th',
            ],
            10 => [
                '/\b(?:10th|ssc|secondary school|matriculation)\b/i' => '10th',
            ],
        ];

        krsort($degrees);

        foreach ($degrees as $patterns) {
            foreach ($patterns as $pattern => $canonical) {
                if (preg_match($pattern, $text)) {
                    return $canonical;
                }
            }
        }

        return null;
    }

    public function normalize(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return $this->highest($value);
    }
}
