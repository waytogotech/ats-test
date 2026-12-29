<?php

namespace App\Services\ResumeCapture;

/** Enrich existing certification rows without changing their keys/types. */
final class CertificationDetailsExtractor
{
    public function enrich(array $rows): array
    {
        foreach ($rows as &$row) {
            if (!is_array($row) || !is_string($row['name'] ?? null) || !empty($row['institution'])) {
                continue;
            }
            $name = trim($row['name']);
            // Explicit provider suffix in an existing certification line.
            if (preg_match('/^(.{5,160}?)\s+[–—-]\s+(.{2,80})$/u', $name, $m)
                && preg_match('/\b(?:learning|university|college|academy|institute|institution|school|training centre|training center)\b/iu', trim($m[2]))
                && !preg_match('/\b(?:19|20)\d{2}\b|@/u', $m[2])) {
                $row['name'] = trim($m[1]);
                $row['institution'] = trim($m[2]);
            } elseif (preg_match('/^NISM\s+Series\b/iu', $name)) {
                // The certification's issuer/acronym is explicit in its title.
                $row['institution'] = 'NISM';
            }
            // Never infer passing year or institution from unrelated resume text.
        }
        unset($row);
        return $rows;
    }
}
