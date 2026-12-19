<?php

namespace App\Services;

use App\Models\Audit\AtsAuditLog;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuditLogService
{
    public static function log(
        string $module,
        string $entityType,
        int $entityId,
        string $action,
        ?User $actor = null,
        array $data = [],
        ?int $organizationId = null
    ): void {
        try {
            $actor = $actor ?? auth()->user();

            $organizationId =
                $organizationId
                ?? $actor?->organization_id
                ?? 1;

            $actorWorkassistMapping = null;

            if ($actor) {
                $actorWorkassistMapping =
                    AtsUserRecruiterMapping::query()
                        ->where(
                            'ats_user_id',
                            $actor->id
                        )
                        ->where(
                            'external_platform',
                            'workassist'
                        )
                        ->first();
            }

            $event = [
                'event_id' =>
                    (string) Str::uuid(),

                'action' =>
                    $action,

                'ats_user_id' =>
                    $actor?->id,

                'workassist_user_id' =>
                    $actorWorkassistMapping
                        ? $actorWorkassistMapping
                            ->external_recruiter_id
                        : null,

                'actor_name' =>
                    $actor
                        ? trim(
                            ($actor->first_name ?? '') .
                            ' ' .
                            ($actor->last_name ?? '')
                        )
                        : 'System',

                'data' =>
                    $data,

                'date' =>
                    now()->format('Y-m-d'),

                'time' =>
                    now()->format('H:i:s'),

                'datetime' =>
                    now()->format(
                        'Y-m-d H:i:s'
                    ),
            ];

            DB::transaction(
                function () use (
                    $organizationId,
                    $module,
                    $entityType,
                    $entityId,
                    $event
                ) {
                    AtsAuditLog::query()
                        ->firstOrCreate(
                            [
                                'organization_id' =>
                                    $organizationId,

                                'module' =>
                                    $module,

                                'entity_type' =>
                                    $entityType,

                                'entity_id' =>
                                    $entityId,
                            ],
                            [
                                'activity_logs' =>
                                    [],
                            ]
                        );

                    $auditLog =
                        AtsAuditLog::query()
                            ->where(
                                'organization_id',
                                $organizationId
                            )
                            ->where(
                                'module',
                                $module
                            )
                            ->where(
                                'entity_type',
                                $entityType
                            )
                            ->where(
                                'entity_id',
                                $entityId
                            )
                            ->lockForUpdate()
                            ->first();

                    $logs =
                        $auditLog->activity_logs
                        ?? [];

                    $logs[] =
                        $event;

                    $auditLog->update([
                        'activity_logs' =>
                            $logs,
                    ]);
                }
            );
        } catch (\Throwable $e) {
            /*
             * Audit logging must never break
             * the original business action.
             */
            Log::error(
                'ATS audit log error',
                [
                    'module' =>
                        $module,

                    'entity_type' =>
                        $entityType,

                    'entity_id' =>
                        $entityId,

                    'action' =>
                        $action,

                    'error' =>
                        $e->getMessage(),

                    'file' =>
                        $e->getFile(),

                    'line' =>
                        $e->getLine(),
                ]
            );
        }
    }
    public static function getEntityLog(
    int $organizationId,
    string $module,
    string $entityType,
    int $entityId
): array {
    $auditLog =
        \App\Models\Audit\AtsAuditLog::query()
            ->where(
                'organization_id',
                $organizationId
            )
            ->where(
                'module',
                $module
            )
            ->where(
                'entity_type',
                $entityType
            )
            ->where(
                'entity_id',
                $entityId
            )
            ->first();

    return [
        'module' =>
            $module,

        'entity_type' =>
            $entityType,

        'entity_id' =>
            $entityId,

        'activity_logs' =>
            $auditLog
                ? (
                    $auditLog->activity_logs
                    ?? []
                )
                : [],
    ];
}
}