<?php

namespace App\Services\ResumeCapture;

final class ProfileFieldsExtractor
{
    public function __construct(private readonly ProfileSectionReader $reader)
    {
    }

    /**
     * Only explicit salary labels are processed. An ambiguous labelled value
     * clears the legacy partial match rather than turning a range into a point.
     * A missing label leaves the previous parser's behavior unchanged.
     */
    public function salary(string $text, string $type): ?array
    {
        $label = $type === 'expected'
            ? 'expected\s+(?:ctc|salary|package)|ectc'
            : 'current\s+(?:ctc|salary|package)|cctc';
        $values = $this->reader->labelValues($text, $label);
        if ($values === []) {
            return null;
        }

        $unknown = ['amount' => null, 'currency' => null, 'unit' => null];
        $results = [];
        foreach ($values as $value) {
            $value = trim($value, " \t.");
            if (!preg_match('~^(?:INR\s*|Rs\.?\s*|₹\s*)?((?:\d{1,3}(?:,\d{2,3})+,\d{3}|\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)\s*(lpa|lakhs?|lacs?|per annum|p\.?a\.?|annually|per year|yearly|monthly|per month|p\.?m\.?)(?:\s+(per annum|p\.?a\.?|annually|per year|yearly|monthly|per month|p\.?m\.?))?\s*(?:\(\s*negotiable\s*\))?\s*$~iu', $value, $m)) {
                return $unknown;
            }
            $amount = (float) str_replace(',', '', $m[1]);
            if (!is_finite($amount) || $amount <= 0) {
                return $unknown;
            }
            $unit = strtolower($m[2]);
            $basis = strtolower($m[3] ?? '');
            if (preg_match('/^(?:lpa|lakhs?|lacs?)$/i', $unit)) {
                $monthly = preg_match('/^(?:monthly|per month|p\.?m\.?)$/i', $basis) === 1;
                if ($unit === 'lpa' && $monthly) {
                    return $unknown; // Contradictory units.
                }
                $result = ['amount' => $monthly ? $amount * 100000 : $amount,
                    'currency' => 'INR', 'unit' => $monthly ? 'monthly' : 'lpa'];
            } elseif ($basis !== '') {
                return $unknown; // Repeated or contradictory time units.
            } elseif (preg_match('/^(?:monthly|per month|p\.?m\.?)$/i', $unit)) {
                $result = ['amount' => $amount, 'currency' => 'INR', 'unit' => 'monthly'];
            } else {
                $result = ['amount' => round($amount / 100000, 6), 'currency' => 'INR', 'unit' => 'lpa'];
            }
            // A currency/year label without "lakh" denotes rupees per year.
            $results[json_encode($result)] = $result;
        }
        return count($results) === 1 ? reset($results) : $unknown;
    }

    public function noticePeriod(string $text): ?string
    {
        $values = $this->reader->labelValues($text, 'notice period|joining availability|availability to join');
        if (count($values) !== 1) {
            return null;
        }
        $value = trim($values[0], " \t.");
        if (preg_match('/^(?:immediate(?:ly)?|immediate joiner|available immediately|0\s*days?)$/iu', $value)) {
            return 'Immediate';
        }
        if (preg_match('/^(\d{1,3})\s*(days?|weeks?|months?)$/iu', $value, $m)) {
            return (int) $m[1] . ' ' . ucfirst(strtolower($m[2]));
        }
        return null;
    }

    /**
     * Keep only city/region-like literal values. No place inference or mapping
     * from a company, education, birthplace or preferred location.
     */
    public function currentLocation(string $text): ?string
    {
        $values = $this->reader->labelValues($text, 'current location|current city|present location|based in');
        if (count($values) !== 1) {
            return null;
        }
        $value = trim($values[0]);
        return $this->validLocation($value) ? $value : null;
    }

    public function preferredLocations(string $text): array
    {
        $values = $this->reader->labelValues($text, 'preferred locations?|preferred job locations?|location preferences?|preferred cities');
        $locations = [];
        foreach ($values as $value) {
            foreach (preg_split('/\s*(?:,|\/|;|\band\b)\s*/iu', $value) ?: [] as $location) {
                $location = trim($location);
                if ($this->validLocation($location)) {
                    $locations[mb_strtolower($location)] = $location;
                }
            }
        }
        return array_values($locations);
    }

    private function validLocation(string $value): bool
    {
        return mb_strlen($value) >= 2 && mb_strlen($value) <= 80
            && preg_match("/^[\p{L}][\p{L}\p{M} .'-]*(?:,\s*[\p{L}][\p{L}\p{M} .'-]*){0,2}$/u", $value) === 1
            && preg_match('/\b(?:not specified|any|anywhere|negotiable|remote|address|notice|salary|designation|company|experience|relocate|preference|education|unknown|none)\b/iu', $value) !== 1
            && !in_array(mb_strtolower($value), ['na', 'n/a', 'nil'], true);
    }

    /** Only unambiguous explicitly stated dates of birth, never age inference. */
    public function birthDate(string $text): ?string
    {
        $values = $this->reader->labelValues($text, 'date of birth|birth date|d\.?o\.?b\.?');
        if (count($values) !== 1) {
            return null;
        }
        $value = preg_replace('/\b(\d{1,2})(?:st|nd|rd|th)\b/iu', '$1', $values[0]) ?? $values[0];
        if (preg_match('/\p{L}/u', $value)) {
            $value = preg_replace('/[-,]+/u', ' ', $value) ?? $value;
            $value = preg_replace('/\s+/u', ' ', trim($value)) ?? $value;
        } else {
            $value = str_replace(['/', '.'], '-', trim($value));
        }
        foreach (['Y-m-d', 'd-m-Y', 'd M Y', 'd F Y', 'M d Y', 'F d Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))
                && $date < new \DateTimeImmutable('today') && (int) $date->format('Y') >= 1900) {
                return $date->format('Y-m-d');
            }
        }
        return null;
    }

    public function explicitText(string $text, string $label): ?string
    {
        $values = $this->reader->labelValues($text, $label);
        if (count($values) !== 1) {
            return null;
        }
        $value = trim($values[0]);
        if ($value === '' || preg_match('/^(?:n\/?a|nil|none|not applicable|unknown)$/iu', $value)
            || preg_match('/@|https?:\/\/|\b\d{10,}\b/u', $value)) {
            return null;
        }
        return $value;
    }
}
