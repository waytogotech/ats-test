<?php

namespace App\Services;

use App\Models\AtsNotification;
use Illuminate\Support\Facades\Log;

class AtsNotificationService
{
    public static function send(
        int $userId,
        string $module,
        string $process,
        string $type,
        string $title,
        ?string $message = null,
        ?string $entityType = null,
        ?int $entityId = null,
        array $data = [],
        array $redirectData = [],
        ?int $organizationId = null,
        ?int $createdBy = null
    ): ?AtsNotification {
        try {

            return AtsNotification::create([
                'organization_id' => $organizationId,

                'user_id' => $userId,

                'created_by' => $createdBy,

                'module' => $module,

                'process' => $process,

                'type' => $type,

                'title' => $title,

                'message' => $message,

                'entity_type' => $entityType,

                'entity_id' => $entityId,

                'data' => ! empty($data)
                    ? $data
                    : null,

                'redirect_data' => ! empty($redirectData)
                    ? $redirectData
                    : null,

                'is_read' => false,

                'read_at' => null,
            ]);

        } catch (\Throwable $e) {

            Log::error(
                'ATS notification create error: ' .
                $e->getMessage(),
                [
                    'user_id' => $userId,

                    'organization_id' =>
                        $organizationId,

                    'module' =>
                        $module,

                    'process' =>
                        $process,

                    'type' =>
                        $type,

                    'entity_type' =>
                        $entityType,

                    'entity_id' =>
                        $entityId,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return null;
        }
    }

    public static function sendToUsers(
        array $userIds,
        string $module,
        string $process,
        string $type,
        string $title,
        ?string $message = null,
        ?string $entityType = null,
        ?int $entityId = null,
        array $data = [],
        array $redirectData = [],
        ?int $organizationId = null,
        ?int $createdBy = null
    ): void {
        $userIds = collect($userIds)
            ->filter()
            ->map(
                fn ($userId) =>
                    (int) $userId
            )
            ->unique()
            ->values();

        foreach ($userIds as $userId) {

            self::send(
                userId: $userId,

                module: $module,

                process: $process,

                type: $type,

                title: $title,

                message: $message,

                entityType: $entityType,

                entityId: $entityId,

                data: $data,

                redirectData: $redirectData,

                organizationId: $organizationId,

                createdBy: $createdBy
            );
        }
    }
}