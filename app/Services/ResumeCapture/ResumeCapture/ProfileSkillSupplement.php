<?php

namespace App\Services\ResumeCapture;

/**
 * Keep the existing parser's ranking and 10-skill cap. Supplement only
 * evidenced skills from captured work titles/responsibilities.
 */
final class ProfileSkillSupplement
{
    private const PATTERNS = [
        'Relationship Management' => '\brelationship manager\b|\brelationship management\b|\brelationship (?:deepening|building)\b',
        'Portfolio Management' => '\bportfolio management\b|\bmanag(?:e[sd]?|ing)\s+(?:an?\s+|the\s+)?(?:client\s+|customer\s+|mapped\s+|existing\s+)?portfolio\b|\bhandling\s+(?:a\s+|the\s+)?mapped\s+book\b',
        'Client Acquisition' => '\bclient acquisition\b|\bcustomer acquisition\b|\bacquir(?:e[sd]?|ing)\s+(?:new\s+)?(?:high net worth\s+)?(?:clients|customers|accounts)\b',
        'Cross Selling' => '\bcross[\s-]*sell(?:s|ing)?\b',
        'CASA' => '\bCASA\b|\b(?:saving|savings)\s+and\s+current\s+accounts?\b',
        'Loan Against Property' => '\bloan against property\b',
        'Home Loans' => '\bhome\s+loans?\b',
        'Business Lending' => '\bbusiness\s+loans?\b|\bbusiness lending\b',
        'Forex Operations' => '\bforex operations\b|\b(?:trade\s*&\s*forex|trade\s+and\s+forex|forex\s+transactions)\b',
        'Demat Operations' => '\bdemat operations\b|\bhandling\s*:?[ ]*(?:the\s+)?(?:demat|casa\s+account\s*,\s*demat)\s+accounts?\b',
    ];

    public function enrich(array $existing, array $history): array
    {
        $result = [];
        $seen = [];
        $key = static function (string $skill): string {
            $skill = preg_replace('/\s*\(LAP\)\s*$/iu', '', $skill) ?? $skill;
            return preg_replace('/[\s-]+/u', ' ', mb_strtolower(trim($skill))) ?? mb_strtolower(trim($skill));
        };
        foreach ($existing as $skill) {
            if (!is_string($skill) || trim($skill) === '') {
                continue;
            }
            $k = $key($skill);
            if (!isset($seen[$k])) {
                $result[] = $skill;
                $seen[$k] = true;
            }
        }

        // Current role first. Do not infer competencies from employer names.
        usort($history, static fn (array $a, array $b): int => ((int) ($b['is_current'] ?? false)) <=> ((int) ($a['is_current'] ?? false)));
        foreach ($history as $job) {
            $evidence = trim((string) ($job['job_title'] ?? '') . ' ' . (string) ($job['description'] ?? ''));
            $evidence = preg_replace('/\s+/u', ' ', $evidence) ?? $evidence;
            foreach (self::PATTERNS as $skill => $pattern) {
                $k = $key($skill);
                if (isset($seen[$k]) || count($result) >= 10) {
                    continue;
                }
                if ($skill === 'Relationship Management' && isset($seen[$key('Client Relationship Management')])) {
                    continue;
                }
                if ($skill === 'Portfolio Management' && isset($seen[$key('HNI Portfolio Management')])) {
                    continue;
                }
                // An explicitly negated claim is not evidence of the skill.
                if (preg_match('~\b(?:no experience (?:in|with)|not experienced in|no knowledge of)\s+(?:' . $pattern . ')~iu', $evidence)) {
                    continue;
                }
                if (preg_match('~' . $pattern . '~iu', $evidence)) {
                    $result[] = $skill;
                    $seen[$k] = true;
                }
            }
        }
        return $result;
    }
}
