<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_workassist_candidate_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('external_candidate_id');
            $table->json('profile_values');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(
                ['organization_id', 'external_candidate_id'],
                'wa_candidate_profile_org_external_unique'
            );
        });

        // Seed already saved ATS-local trackers. Do not modify the source rows.
        // The latest valid nonblank value per common field wins.
        try {
            DB::transaction(function () {
                $this->backfillCommonProfiles();
            }, 3);
        } catch (\Throwable $e) {
            Schema::dropIfExists('ats_workassist_candidate_profiles');
            throw $e;
        }
    }

    private function backfillCommonProfiles(): void
    {
        // Historic trackers contain snapshots, not per-field edit history.
        // Only copy the agreed common fields that pass their existing rules.
        $rules = [
            'full_name' => 'required|string|max:150',
            'email' => 'required|email:rfc|max:255',
            'mobile_number' => 'required|string|digits:10',
            'gender' => 'required|string|max:50',
            'date_of_birth' => 'required|date|before:today',
            'current_company' => 'required|string|max:255',
            'current_job_title' => 'required|string|max:255',
            'current_ctc' => 'required|numeric|min:0',
            'total_experience' => 'required|numeric|min:0',
            'highest_education' => 'required|string|max:255',
            'skills' => 'required|array|min:1',
            'current_location' => 'required|string|max:255',
            'notice_period' => 'required|string|max:100',
        ];

        $currentKey = null;
        $values = [];

        $flush = function () use (&$currentKey, &$values): void {
            if ($currentKey === null || $values === []) {
                return;
            }

            DB::table('ats_workassist_candidate_profiles')->insert(
                array_merge($currentKey, [
                    'profile_values' => json_encode(
                        $values,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                    ),
                    'created_by' => null,
                    'updated_by' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
            );
        };

        $trackers = DB::table('ats_candidate_job_trackers')
            ->select('id', 'organization_id', 'external_candidate_id',
                'candidate_key', 'tracker_values', 'updated_at')
            ->where('candidate_source', 'workassist_candidate')
            ->whereNull('candidate_id')
            ->where('organization_id', '>', 0)
            ->where('external_candidate_id', '>', 0)
            ->orderBy('organization_id')
            ->orderBy('external_candidate_id')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->lazy(500);

        foreach ($trackers as $tracker) {
            $key = [
                'organization_id' => (int) $tracker->organization_id,
                'external_candidate_id' => (int) $tracker->external_candidate_id,
            ];

            if ($key !== $currentKey) {
                $flush();
                $currentKey = $key;
                $values = [];
            }

            if ($tracker->candidate_key !== 'wa:'.$key['external_candidate_id']) {
                continue;
            }

            $snapshot = json_decode($tracker->tracker_values ?? '{}', true);

            if (! is_array($snapshot)) {
                continue;
            }

            foreach ($rules as $field => $rule) {
                if (array_key_exists($field, $values) || ! isset($snapshot[$field])) {
                    continue;
                }

                $value = $snapshot[$field];

                if (is_string($value)) {
                    $value = trim($value);
                    if (in_array(strtolower($value), ['', 'not updated', 'null'], true)) {
                        continue;
                    }
                }

                $fieldRules = ['value' => $rule];

                if ($field === 'skills') {
                    $fieldRules['value.*'] = 'required|string|max:100|distinct:ignore_case';
                    if (is_array($value)) {
                        $value = array_values(array_filter($value, function ($skill) {
                            return is_string($skill) && ! in_array(
                                strtolower(trim($skill)), ['', 'not updated', 'null'], true
                            );
                        }));
                    }
                }

                if (Validator::make(['value' => $value], $fieldRules)->passes()) {
                    $values[$field] = $value;
                }
            }
        }

        $flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_workassist_candidate_profiles');
    }
};
