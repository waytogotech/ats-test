<?php

namespace App\Services\Mis;

use App\Models\AtsMisReportRecipient;
use App\Models\User;

class AtsMisRecipientService
{
    public function resolve(
        int $organizationId
    ): array {
        $superAdminEmails =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'status',
                    'active'
                )
                ->whereNotNull(
                    'email'
                )
                ->where(
                    'email',
                    '!=',
                    ''
                )
                ->role(
                    'super-admin'
                )
                ->pluck(
                    'email'
                );

        $configuredEmails =
            AtsMisReportRecipient::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->where(
                    'is_active',
                    true
                )
                ->whereNotNull(
                    'email'
                )
                ->where(
                    'email',
                    '!=',
                    ''
                )
                ->pluck(
                    'email'
                );

        return $superAdminEmails
            ->merge(
                $configuredEmails
            )
            ->map(
                fn ($email) =>
                    strtolower(
                        trim(
                            (string) $email
                        )
                    )
            )
            ->filter(
                fn ($email) =>
                    filter_var(
                        $email,
                        FILTER_VALIDATE_EMAIL
                    )
            )
            ->unique()
            ->values()
            ->all();
    }
}
