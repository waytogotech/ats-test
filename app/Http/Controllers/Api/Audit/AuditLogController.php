<?php

namespace App\Http\Controllers\Api\Audit;

use App\Http\Controllers\Controller;
use App\Models\Audit\AtsAuditLog;
use App\Services\UserAvatarService;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class AuditLogController extends Controller
{

private ?array $jobAuditStatusNames = null;
  private function formatChangedFields(
    $changedFields,
    bool $isJobAudit = false
): ?array
{
    $decode = static function ($value) {
            if (is_string($value)) {
                $text = ltrim($value);
                if (str_starts_with($text, '{') || str_starts_with($text, '[')) {
                    $decoded = json_decode($text, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        return $decoded;
                    }
                }
            }
            return $value;
        };

        $changedFields = $decode($changedFields);
        if (! is_array($changedFields)) {
            return null;
        }

        $result = [];
        $ignored = ['created_at', 'updated_at'];
        $isHidden = static function (string $field) use ($ignored): bool {
            $field = strtolower($field);
            return in_array($field, $ignored, true)
                || preg_match('/password|token|secret|auth_key|api_key|credential/', $field) === 1;
        };

        $label = static function (string $field): string {
            return str_replace(['Ctc', 'Id', 'Url'], ['CTC', 'ID', 'URL'],
                ucwords(str_replace(['_', '-'], ' ', $field)));
        };

      $display = function (
    $value,
    string $field = ''
) use (
    &$display,
    $decode,
    $isHidden,
    $label,
    $isJobAudit
): string {
            $value = $decode($value);
            if ($value === null || $value === '') {
                return 'Not provided';
            }
            if (is_bool($value)) {
                return $value ? 'Yes' : 'No';
            }
            // Display job status names instead of status IDs.
if (
    $isJobAudit
    && in_array($field, [
        'status_id',
        'admin_status_id',
    ], true)
    && (
        is_int($value)
        || (is_string($value) && ctype_digit($value))
    )
) {

    $this->jobAuditStatusNames ??=
        \Illuminate\Support\Facades\DB::table(
            'ats_master_statuses'
        )
        ->pluck('name', 'id')
        ->all();

    return (string) (
        $this->jobAuditStatusNames[(int) $value]
        ?? $value
    );
}
            if (is_array($value)) {
                $parts = [];
                $list = array_is_list($value);
                foreach ($value as $key => $item) {
                    if ($isHidden((string) $key)) {
                        continue;
                    }
                    $parts[] = ($list ? '' : $label((string) $key) . ': ')
                        . $display($item, (string) $key);
                }
                return $parts ? implode('; ', $parts) : 'None';
            }
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if ($date && $date->format('Y-m-d') === $value) {
                    return $date->format('d M Y');
                }
            }
            return (string) $value;
        };

        $compare = function (string $field, $old, $new) use (&$compare, &$result, $decode, $isHidden, $label, $display) {
            $segments = explode('.', $field);
            $name = end($segments);
            foreach ($segments as $segment) {
                if ($isHidden($segment)) {
                    return;
                }
            }
            $old = $decode($old);
            $new = $decode($new);
            if ($old === $new) {
                return;
            }
            $oldObject = is_array($old) && ! array_is_list($old);
            $newObject = is_array($new) && ! array_is_list($new);
            if (($oldObject || $newObject)
                && ($old === null || is_array($old))
                && ($new === null || is_array($new))) {
                foreach (array_unique(array_merge(array_keys($old ?? []), array_keys($new ?? []))) as $key) {
                    $compare($field . '.' . $key, $old[$key] ?? null, $new[$key] ?? null);
                }
                return;
            }
            $title = $label($name);
            if (isset($result[$title])) {
                $title = implode(' / ', array_map($label, $segments));
            }
            $result[$title] = [
                'old' => $display($old, $name),
                'new' => $display($new, $name),
            ];
        };

        foreach ($changedFields as $field => $change) {
            $change = $decode($change);
            if (is_array($change) && (array_key_exists('old', $change) || array_key_exists('new', $change))) {
                $compare((string) $field, $change['old'] ?? null, $change['new'] ?? null);
            } else {
                $compare((string) $field, null, $change);
            }
        }
        return $result;
    }

    public function show(
        Request $request
    ) {
        /*
        |--------------------------------------------------------------------------
        | Super Admin Only
        |--------------------------------------------------------------------------
        */

        abort_unless(
            $request->user()
                ->hasRole('super-admin'),
            403
        );

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'module' => [
                        'required',
                        'string',
                        'max:50',
                    ],

                    'entity_type' => [
                        'required',
                        'string',
                        'max:100',
                    ],

                    'entity_id' => [
                        'required',
                        'integer',
                        'min:1',
                    ],
                ]
            );

      if ($validator->fails()) {
    return response()->json([
        'status' => 422,
        'message' => $validator->errors()->first(),
        'data' => [
            'errors' => $validator->errors(),
        ],
    ], 422);
}

        /*
        |--------------------------------------------------------------------------
        | Audit Log
        |--------------------------------------------------------------------------
        */

        $auditLog =
            AuditLogService::getEntityLog(
                organizationId:
                    $request->user()
                        ->organization_id
                    ?? 1,

                module:
                    $request->module,

                entityType:
                    $request->entity_type,

                entityId:
                    (int) $request->entity_id
            );

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => 200,

            'message' =>
                'Audit log fetched successfully.',

            'data' => [
                'audit_log' =>
                    $auditLog,
            ],
        ], 200);
    }

    /*
    |--------------------------------------------------------------------------
    | Audit Log Master / Listing
    |--------------------------------------------------------------------------
    |
    | This is a NEW API.
    |
    | Existing show() is not changed.
    |
    | Default response:
    |
    | - unique modules
    | - unique entity types
    | - paginated unique audited entities
    | - audit_log = null
    |
    | When:
    |
    | module
    | entity_type
    | entity_id
    |
    | are supplied, selected entity audit history is also returned
    | with separate audit pagination.
    |
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request
    ) {
        /*
        |--------------------------------------------------------------------------
        | Super Admin Only
        |--------------------------------------------------------------------------
        */

        abort_unless(
            $request->user()
                ->hasRole('super-admin'),
            403
        );

        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        |
        | Existing module/entity flow remains unchanged.
        | Keyword filter is intentionally not used.
        |
        | Activity filters are additive only:
        |
        | from_date
        | to_date
        | action_type
        | user_id
        | status
        |
        |--------------------------------------------------------------------------
        */

        $validator =
            Validator::make(
                $request->all(),
                [
                    'module' => [
                        'nullable',
                        'string',
                        'max:50',
                    ],

                    'entity_type' => [
                        'nullable',
                        'string',
                        'max:100',
                    ],

                    'entity_id' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],

                    'entity_search' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'from_date' => [
                        'nullable',
                        'date',
                    ],

                    'to_date' => [
                        'nullable',
                        'date',
                        'after_or_equal:from_date',
                    ],

                    'action_type' => [
                        'nullable',
                        'string',
                        'max:100',
                    ],

                    'user_id' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],

                    'status' => [
                        'nullable',
                        'in:success',
                    ],

                    'audit_page' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],

                    'audit_per_page' => [
                        'nullable',
                        'integer',
                        'min:1',
                        'max:100',
                    ],
                ]
            );

        if ($validator->fails()) {
    return response()->json([
        'status' => 422,
        'message' => $validator->errors()->first(),
        'data' => [
            'errors' => $validator->errors(),
        ],
    ], 422);
}

        /*
        |--------------------------------------------------------------------------
        | Organization
        |--------------------------------------------------------------------------
        */

        $organizationId =
            (int) (
                $request->user()
                    ->organization_id
                ?? 1
            );

        /*
        |--------------------------------------------------------------------------
        | Audit Pagination Only
        |--------------------------------------------------------------------------
        */

        $auditPage =
            max(
                1,
                (int) $request->get(
                    'audit_page',
                    1
                )
            );

        $auditPerPage =
            (int) $request->get(
                'audit_per_page',
                10
            );

        $auditPerPage =
            max(
                1,
                min(
                    $auditPerPage,
                    100
                )
            );

        /*
        |--------------------------------------------------------------------------
        | Unique Modules
        |--------------------------------------------------------------------------
        |
        | Existing master flow remains unchanged:
        | always unique, no search, no pagination.
        |
        |--------------------------------------------------------------------------
        */

        $modules =
            AtsAuditLog::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereNotNull('module')
                ->where('module', '!=', '')
                ->select('module')
                ->distinct()
                ->orderBy('module')
                ->pluck('module')
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Entities
        |--------------------------------------------------------------------------
        |
        | Existing master flow remains unchanged:
        |
        | Default = blank array.
        | Module selected = only that module's audited entities.
       | entity_search = entity ID, name, email, exact mobile,
| candidate ID, job ID, job title, company ID and company name.
        | No entity pagination.
        |
        |--------------------------------------------------------------------------
        */

        $entities = collect([]);

        if (
            $request->filled(
                'module'
            )
        ) {
            $entityQuery =
                AtsAuditLog::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'module',
                        $request->module
                    );

            if (
                $request->filled(
                    'entity_type'
                )
            ) {
                $entityQuery
                    ->where(
                        'entity_type',
                        $request->entity_type
                    );
            }

            $entities =
                $entityQuery
                    ->orderByDesc(
                        'updated_at'
                    )
                  ->get()
->filter(function (AtsAuditLog $auditLog) use ($request) {
    return $this->matchesEntitySearch(
        $auditLog,
        trim((string) $request->input('entity_search', ''))
    );
})
->map(
                        function (
                            AtsAuditLog $auditLog
                        ) {
                            return [
                                'module' =>
                                    $auditLog->module,

                                'entity_type' =>
                                    $auditLog
                                        ->entity_type,

                                'entity_id' =>
                                    (int) $auditLog
                                        ->entity_id,

                                'display_name' =>
                                    $this
                                        ->resolveEntityDisplayName(
                                            $auditLog
                                        ),
                            ];
                        }
                    )
                    ->unique(
                        function (
                            array $entity
                        ) {
                            return
                                $entity['module']
                                . '|'
                                . $entity['entity_type']
                                . '|'
                                . $entity['entity_id'];
                        }
                    )
                    ->values();

           
        }

        /*
        |--------------------------------------------------------------------------
        | Activity Log Source
        |--------------------------------------------------------------------------
        |
        | Each entity still keeps all activities in the existing JSON column.
        | Nothing is changed in audit saving.
        |
        | We flatten the JSON only for the Activity Logs screen response.
        |
        |--------------------------------------------------------------------------
        */

        $auditRows =
            AtsAuditLog::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->select([
                    'id',
                    'organization_id',
                    'module',
                    'entity_type',
                    'entity_id',
                    'activity_logs',
                    'created_at',
                    'updated_at',
                ])
                ->get();

        $allActivityLogs = collect();

        foreach (
            $auditRows
            as $auditRow
        ) {
            foreach (
                ($auditRow->activity_logs ?? [])
                as $activity
            ) {
                $allActivityLogs->push([
                    'audit_record' =>
                        $auditRow,

                    'activity' =>
                        $activity,
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Filter Masters - Activity Screen
        |--------------------------------------------------------------------------
        |
        | Module master remains the existing $modules response.
        | These are only the additional dropdown masters required by the UI.
        |
        |--------------------------------------------------------------------------
        */

        $actionTypes =
            $allActivityLogs
                ->pluck('activity.action')
                ->filter()
                ->map(
                    fn ($action) =>
                        (string) $action
                )
                ->unique()
                ->sort()
                ->values()
                ->map(
                    function ($action) {
                        return [
                            'value' =>
                                $action,

                            'label' =>
                                $this
                                    ->activityActionLabel(
                                        $action
                                    ),
                        ];
                    }
                )
                ->values();

        $actorIds =
            $allActivityLogs
                ->pluck(
                    'activity.ats_user_id'
                )
                ->filter(
                    fn ($id) =>
                        is_numeric($id)
                        && (int) $id > 0
                )
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values();

        $actorUsers =
            User::with('roles:id,name')
                ->whereIn(
                    'id',
                    $actorIds->all()
                )
                ->get()
                ->keyBy('id');

        $users =
            $allActivityLogs
                ->filter(
                    fn ($item) =>
                        ! empty(
                            data_get(
                                $item,
                                'activity.ats_user_id'
                            )
                        )
                )
                ->map(
                    function ($item) use (
                        $actorUsers
                    ) {
                        $activity =
                            $item['activity'];

                        $atsUserId =
                            (int) (
                                $activity[
                                    'ats_user_id'
                                ]
                                ?? 0
                            );

                        $actorUser =
                            $actorUsers->get(
                                $atsUserId
                            );

                        return [
                            'id' =>
                                $atsUserId,

                            'name' =>
                                $activity[
                                    'actor_name'
                                ]
                                ?? $actorUser?->full_name
                                ?? ('User #' . $atsUserId),
                                'profile_image' => $actorUser
    ? app(UserAvatarService::class)->cachedAvatarUrl($actorUser)
    : null,

                            'role' =>
                                $actorUser?->roles
                                    ?->pluck('name')
                                    ->values()
                                    ->first(),
                        ];
                    }
                )
                ->unique('id')
                ->sortBy('name')
                ->values();

        $statuses =
            $allActivityLogs
                ->map(
                    function ($item) {
                        $status =
                            data_get(
                                $item,
                                'activity.status'
                            )
                            ?? 'success';

                        return [
                            'value' =>
                                (string) $status,

                            'label' =>
                                ucwords(
                                    str_replace(
                                        '_',
                                        ' ',
                                        (string) $status
                                    )
                                ),
                        ];
                    }
                )
                ->unique('value')
                ->sortBy('label')
                ->values();

        /*
        |--------------------------------------------------------------------------
        | Activity Filters
        |--------------------------------------------------------------------------
        |
        | Image-required filters only:
        |
        | Date Range
        | Module
        | Action Type
        | User
        | Status
        |
        | Keyword is intentionally skipped.
        |
        |--------------------------------------------------------------------------
        */

        $filteredActivityLogs =
            $allActivityLogs
                ->filter(
                    function ($item) use (
                        $request
                    ) {
                        /** @var AtsAuditLog $auditRecord */
                        $auditRecord =
                            $item[
                                'audit_record'
                            ];

                        $activity =
                            $item['activity'];

                        if (
                            $request->filled(
                                'module'
                            )
                            &&
                            $auditRecord->module
                            !== $request->module
                        ) {
                            return false;
                        }

                        if (
                            $request->filled(
                                'entity_type'
                            )
                            &&
                            $auditRecord->entity_type
                            !== $request->entity_type
                        ) {
                            return false;
                        }

                        if (
                            $request->filled(
                                'entity_id'
                            )
                            &&
                            (int) $auditRecord->entity_id
                            !==
                            (int) $request->entity_id
                        ) {
                            return false;
                        }

                        if (
                            $request->filled(
                                'action_type'
                            )
                            &&
                            (string) (
                                $activity['action']
                                ?? ''
                            )
                            !==
                            (string) $request
                                ->action_type
                        ) {
                            return false;
                        }

                        if (
                            $request->filled(
                                'user_id'
                            )
                            &&
                            (int) (
                                $activity[
                                    'ats_user_id'
                                ]
                                ?? 0
                            )
                            !==
                            (int) $request->user_id
                        ) {
                            return false;
                        }

                        if (
                            $request->filled(
                                'status'
                            )
                        ) {
                            $activityStatus =
                                (string) (
                                    $activity['status']
                                    ?? 'success'
                                );

                            if (
                                $activityStatus
                                !==
                                (string) $request->status
                            ) {
                                return false;
                            }
                        }

                        $activityDate =
                            $this
                                ->activityDateValue(
                                    $activity
                                );

                        if (
                            $request->filled(
                                'from_date'
                            )
                        ) {
                            if (
                                ! $activityDate
                                ||
                                $activityDate->lt(
                                    Carbon::parse(
                                        $request->from_date
                                    )->startOfDay()
                                )
                            ) {
                                return false;
                            }
                        }

                        if (
                            $request->filled(
                                'to_date'
                            )
                        ) {
                            if (
                                ! $activityDate
                                ||
                                $activityDate->gt(
                                    Carbon::parse(
                                        $request->to_date
                                    )->endOfDay()
                                )
                            ) {
                                return false;
                            }
                        }

                        return true;
                    }
                )
                ->sortByDesc(
                    function ($item) {
                        return optional(
                            $this
                                ->activityDateValue(
                                    $item['activity']
                                )
                        )->timestamp
                        ?? 0;
                    }
                )
                ->values();

        $totalActivityLogs =
            $filteredActivityLogs
                ->count();

        $activityLastPage =
            max(
                1,
                (int) ceil(
                    $totalActivityLogs
                    /
                    $auditPerPage
                )
            );

        if (
            $auditPage
            >
            $activityLastPage
        ) {
            $auditPage =
                $activityLastPage;
        }

        $activityOffset =
            (
                $auditPage
                -
                1
            )
            *
            $auditPerPage;

        $activityItems =
            $filteredActivityLogs
                ->slice(
                    $activityOffset,
                    $auditPerPage
                )
                ->map(
                    function ($item) use (
                        $actorUsers
                    ) {
                        return $this
                            ->formatActivityLogItem(
                                $item[
                                    'audit_record'
                                ],
                                $item[
                                    'activity'
                                ],
                                $actorUsers
                            );
                    }
                )
                ->values();

        $activityLogsResponse = [
            'current_page' =>
                $auditPage,

            'data' =>
                $activityItems,

            'from' =>
                $totalActivityLogs > 0
                    ? $activityOffset + 1
                    : null,

            'last_page' =>
                $activityLastPage,

            'per_page' =>
                $auditPerPage,

            'to' =>
                $totalActivityLogs > 0
                    ? min(
                        $activityOffset
                        +
                        $auditPerPage,
                        $totalActivityLogs
                    )
                    : null,

            'total' =>
                $totalActivityLogs,
        ];

        /*
        |--------------------------------------------------------------------------
        | Selected Entity Audit Log
        |--------------------------------------------------------------------------
        |
        | Existing selected entity flow remains unchanged.
        | Only activity_logs are paginated.
        |
        |--------------------------------------------------------------------------
        */

        $selectedAuditLog = null;

        if (
            $request->filled(
                'module'
            )
            &&
            $request->filled(
                'entity_type'
            )
            &&
            $request->filled(
                'entity_id'
            )
        ) {
            $auditRecord =
                AtsAuditLog::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'module',
                        $request->module
                    )
                    ->where(
                        'entity_type',
                        $request->entity_type
                    )
                    ->where(
                        'entity_id',
                        (int) $request
                            ->entity_id
                    )
                    ->first();

            if (
                $auditRecord
            ) {
                $activityLogs =
                    $auditRecord
                        ->activity_logs
                    ?? [];

                $activityLogs =
                    array_values(
                        array_reverse(
                            $activityLogs
                        )
                    );

                $totalAuditLogs =
                    count(
                        $activityLogs
                    );

                $lastPage =
                    max(
                        1,
                        (int) ceil(
                            $totalAuditLogs
                            /
                            $auditPerPage
                        )
                    );

                $selectedAuditPage =
                    min(
                        $auditPage,
                        $lastPage
                    );

                $offset =
                    (
                        $selectedAuditPage
                        -
                        1
                    )
                    *
                    $auditPerPage;

                $paginatedActivityLogs =
                    array_slice(
                        $activityLogs,
                        $offset,
                        $auditPerPage
                    );

                $selectedAuditLog = [
                    'module' =>
                        $auditRecord
                            ->module,

                    'entity_type' =>
                        $auditRecord
                            ->entity_type,

                    'entity_id' =>
                        (int) $auditRecord
                            ->entity_id,

                    'display_name' =>
                        $this
                            ->resolveEntityDisplayName(
                                $auditRecord
                            ),

                    'activity_logs' => [
                        'current_page' =>
                            $selectedAuditPage,

                        'data' =>
                            $paginatedActivityLogs,

                        'from' =>
                            $totalAuditLogs > 0
                                ? $offset + 1
                                : null,

                        'last_page' =>
                            $lastPage,

                        'per_page' =>
                            $auditPerPage,

                        'to' =>
                            $totalAuditLogs > 0
                                ? min(
                                    $offset
                                    +
                                    $auditPerPage,
                                    $totalAuditLogs
                                )
                                : null,

                        'total' =>
                            $totalAuditLogs,
                    ],
                ];
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Activity Logs Laravel Pagination Response
        |--------------------------------------------------------------------------
        |
        | Existing activity filter/master logic remains unchanged.
        | Only pagination response is wrapped with LengthAwarePaginator so it
        | matches the Job List style including URL links.
        |
        |--------------------------------------------------------------------------
        */

        $activityLogsPaginator =
            new \Illuminate\Pagination\LengthAwarePaginator(
                $activityItems,
                $totalActivityLogs,
                $auditPerPage,
                $auditPage,
                [
                    'path' =>
                        $request->url(),

                    'query' =>
                        $request->except(
                            'audit_page'
                        ),

                    'pageName' =>
                        'audit_page',
                ]
            );

        $activityLogsResponse =
            $activityLogsPaginator
                ->toArray();

        if (
            $selectedAuditLog
            &&
            isset(
                $selectedAuditLog[
                    'activity_logs'
                ]
            )
        ) {
            $selectedAuditActivityPaginator =
                new \Illuminate\Pagination\LengthAwarePaginator(
                    collect(
                        $selectedAuditLog[
                            'activity_logs'
                        ]['data']
                        ?? []
                    ),
                    (int) (
                        $selectedAuditLog[
                            'activity_logs'
                        ]['total']
                        ?? 0
                    ),
                    $auditPerPage,
                    (int) (
                        $selectedAuditLog[
                            'activity_logs'
                        ]['current_page']
                        ?? 1
                    ),
                    [
                        'path' =>
                            $request->url(),

                        'query' =>
                            $request->except(
                                'audit_page'
                            ),

                        'pageName' =>
                            'audit_page',
                    ]
                );

            $selectedAuditLog[
                'activity_logs'
            ] =
                $selectedAuditActivityPaginator
                    ->toArray();
        }

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => 200,

            'message' =>
                'Audit log data fetched successfully.',

            'data' => [
                /* Existing master flow */
                'modules' =>
                    $modules,

                'entities' =>
                    $entities,

                /* UI filter masters */
                'activity_filter_master' => [
                    'action_types' =>
                        $actionTypes,

                    'users' =>
                        $users,

                    'statuses' =>
                        $statuses,
                ],

                /* Activity Logs screen list */
                'activity_logs' =>
                    $activityLogsResponse,

                /* Existing selected entity flow */
                'audit_log' =>
                    $selectedAuditLog,
            ],
        ], 200);
    }

    private function activityActionLabel(
        ?string $action
    ): ?string {
        if (
            $action === null
            ||
            trim($action) === ''
        ) {
            return null;
        }

        return ucwords(
            str_replace(
                '_',
                ' ',
                trim($action)
            )
        );
    }

    private function activityDateValue(
        array $activity
    ): ?Carbon {
        try {
            if (
                ! empty(
                    $activity['datetime']
                )
            ) {
                return Carbon::parse(
                    $activity['datetime']
                );
            }

            if (
                ! empty(
                    $activity['date']
                )
            ) {
                return Carbon::parse(
                    trim(
                        $activity['date']
                        . ' '
                        . (
                            $activity['time']
                            ?? '00:00:00'
                        )
                    )
                );
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    private function formatActivityLogItem(
        AtsAuditLog $auditRecord,
        array $activity,
        $actorUsers
    ): array {
        $atsUserId =
            ! empty(
                $activity['ats_user_id']
            )
                ? (int) $activity[
                    'ats_user_id'
                ]
                : null;

        $actorUser =
            $atsUserId
                ? $actorUsers->get(
                    $atsUserId
                )
                : null;

        $activityDate =
            $this
                ->activityDateValue(
                    $activity
                );

        $displayName =
            $this
                ->resolveEntityDisplayName(
                    $auditRecord
                );

        $action =
            (string) (
                $activity['action']
                ?? ''
            );

        $actionLabel =
            $this
                ->activityActionLabel(
                    $action
                );

        $entityLabel =
            ucwords(
                str_replace(
                    '_',
                    ' ',
                    (string) $auditRecord
                        ->entity_type
                )
            );

        $details =
            trim(
                ($actionLabel ?: 'Activity')
                . ' '
                . $entityLabel
                . ': '
                . $displayName
                . ' (ID: '
                . $auditRecord->entity_id
                . ')'
            );

        return [
            'event_id' =>
                $activity['event_id']
                ?? null,

            'datetime' =>
                $activityDate?->format(
                    'Y-m-d H:i:s'
                ),

            'date' =>
                $activityDate?->format(
                    'Y-m-d'
                ),

            'display_date' =>
                $activityDate?->format(
                    'd M Y'
                ),

            'time' =>
                $activityDate?->format(
                    'h:i A'
                ),

            'user' => [
                'ats_user_id' =>
                    $atsUserId,

                'workassist_user_id' =>
                    ! empty(
                        $activity[
                            'workassist_user_id'
                        ]
                    )
                        ? (int) $activity[
                            'workassist_user_id'
                        ]
                        : null,

                'name' =>
                    $activity['actor_name']
                    ?? $actorUser?->full_name,
                    'profile_image' => $actorUser
    ? app(UserAvatarService::class)->cachedAvatarUrl($actorUser)
    : null,

                'role' =>
                    $actorUser?->roles
                        ?->pluck('name')
                        ->values()
                        ->first(),
            ],

            'module' =>
                $auditRecord->module,

            'entity_type' =>
                $auditRecord->entity_type,

            'entity_id' =>
                (int) $auditRecord
                    ->entity_id,

            'display_name' =>
                $displayName,

            'action' =>
                $action,

            'action_label' =>
                $actionLabel,

            'details' =>
                $details,

            'status' =>
                (string) (
                    $activity['status']
                    ?? 'success'
                ),

        'change_details' =>
    $this->formatChangedFields(
        data_get(
            $activity,
            'data.changed_fields'
        ),
        $auditRecord->module === 'jobs'
            && $auditRecord->entity_type === 'job'
    ),
        ];
    }
    private function matchesEntitySearch(
    AtsAuditLog $auditLog,
    string $search
): bool {

    if ($search === '') {
        return true;
    }

    $isNumeric = ctype_digit($search);

    $isMobile =
        preg_match('/^[0-9]{10}$/D', $search) === 1;

    // Exact entity ID search
    if (
        $isNumeric
        && (int) $auditLog->entity_id === (int) $search
    ) {
        return true;
    }

    // Existing entity display name search
    if (
        mb_stripos(
            $this->resolveEntityDisplayName($auditLog),
            $search
        ) !== false
    ) {
        return true;
    }

    $idFields = [
        'candidate_id',
        'external_candidate_id',
        'ats_candidate_id',
        'workassist_candidate_id',
        'job_id',
        'external_job_id',
        'ats_job_id',
        'workassist_job_id',
        'company_id',
        'user_id',
        'ats_user_id',
    ];

    $textFields = [
        'name',
        'full_name',
        'first_name',
        'last_name',
        'candidate_name',
        'job_title',
        'title',
        'company_name',
        'email',
        'email_id',
        'email_address',
        'candidate_email',
    ];

    $mobileFields = [
        'mobile',
        'mobile_number',
        'candidate_mobile',
        'candidate_mobile_number',
        'phone',
        'phone_number',
    ];

    $matches = function (
        $value,
        string $field = ''
    ) use (
        &$matches,
        $search,
        $isNumeric,
        $isMobile,
        $idFields,
        $textFields,
        $mobileFields
    ): bool {

        $field = strtolower($field);

        // Never search sensitive fields
        if (
            preg_match(
                '/password|token|secret|auth_key|api_key|credential/',
                $field
            ) === 1
        ) {
            return false;
        }

        if (is_array($value)) {

            foreach ($value as $key => $item) {

                $childField =
                    is_numeric($key)
                    || in_array($key, ['old', 'new'], true)
                        ? $field
                        : (string) $key;

                if ($matches($item, $childField)) {
                    return true;
                }
            }

            return false;
        }

        if (! is_scalar($value)) {
            return false;
        }

        $value = trim((string) $value);

        // Exact mobile number search
        if (in_array($field, $mobileFields, true)) {
            return $isMobile && $value === $search;
        }

        // Exact ID search
        if (in_array($field, $idFields, true)) {
            return $isNumeric
                && ctype_digit($value)
                && (int) $value === (int) $search;
        }

        // Name, email, job title and company name
        if (in_array($field, $textFields, true)) {
            return mb_stripos($value, $search) !== false;
        }

        return false;
    };

    foreach ($auditLog->activity_logs ?? [] as $activity) {

        $data = $activity['data'] ?? [];

        if ($matches($data)) {
            return true;
        }
    }

    return false;
}

    private function resolveEntityDisplayName(
        AtsAuditLog $auditLog
    ): string {
        $activityLogs =
            $auditLog->activity_logs
            ?? [];

        if (
            empty(
                $activityLogs
            )
        ) {
            return $this
                ->fallbackEntityDisplayName(
                    $auditLog
                );
        }

        /*
        |--------------------------------------------------------------------------
        | Latest Activity First
        |--------------------------------------------------------------------------
        */

        $activities =
            array_reverse(
                $activityLogs
            );

        foreach (
            $activities
            as $activity
        ) {
            $data =
                $activity['data']
                ?? [];

            $displayName =
                $this
                    ->extractDisplayNameFromData(
                        $data,
                        $auditLog
                    );

            if (
                $displayName
                !== null
                &&
                trim(
                    $displayName
                )
                !== ''
            ) {
                return trim(
                    $displayName
                );
            }
        }

        return $this
            ->fallbackEntityDisplayName(
                $auditLog
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Extract Display Name From Existing Audit Data
    |--------------------------------------------------------------------------
    */

    private function extractDisplayNameFromData(
        array $data,
        AtsAuditLog $auditLog
    ): ?string {
        /*
        |--------------------------------------------------------------------------
        | Users
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['user']['name']
            )
        ) {
            return $data['user']['name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Departments
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['department']['name']
            )
        ) {
            return $data['department']['name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Jobs
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['job']['job_title']
            )
        ) {
            return $data['job']['job_title'];
        }

        if (
            isset(
                $data['job']['title']
            )
        ) {
            return $data['job']['title'];
        }

        /*
        |--------------------------------------------------------------------------
        | Companies
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['company']['company_name']
            )
        ) {
            return $data['company']
                ['company_name'];
        }

        if (
            isset(
                $data['company']['name']
            )
        ) {
            return $data['company']
                ['name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Company HR Contact
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['company_hr_contact']
                    ['full_name']
            )
        ) {
            return $data
                ['company_hr_contact']
                ['full_name'];
        }

        if (
            isset(
                $data['hr_contact']
                    ['full_name']
            )
        ) {
            return $data
                ['hr_contact']
                ['full_name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Pipeline
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['pipeline']['name']
            )
        ) {
            return $data['pipeline']['name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['candidate']
                    ['full_name']
            )
        ) {
            return $data['candidate']
                ['full_name'];
        }

        if (
            isset(
                $data['candidate']['name']
            )
        ) {
            return $data['candidate']['name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Interview
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['interview']
                    ['interview_title']
            )
        ) {
            return $data['interview']
                ['interview_title'];
        }

        /*
        |--------------------------------------------------------------------------
        | Offer
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['offer']
                    ['offer_title']
            )
        ) {
            return $data['offer']
                ['offer_title'];
        }

        /*
        |--------------------------------------------------------------------------
        | Job Approval
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['job_approval']
                    ['job_title']
            )
        ) {
            return $data['job_approval']
                ['job_title'];
        }

        /*
        |--------------------------------------------------------------------------
        | CV Approval
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data['cv_approval']
                    ['candidate_name']
            )
        ) {
            return $data['cv_approval']
                ['candidate_name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Candidate Pipeline Mapping
        |--------------------------------------------------------------------------
        */

        if (
            isset(
                $data[
                    'candidate_pipeline_mapping'
                ]['candidate_name']
            )
        ) {
            return $data[
                'candidate_pipeline_mapping'
            ]['candidate_name'];
        }

        /*
        |--------------------------------------------------------------------------
        | Common Generic Names
        |--------------------------------------------------------------------------
        */

        foreach (
            [
                'name',
                'title',
                'job_title',
                'full_name',
                'company_name',
                'interview_title',
                'offer_title',
            ]
            as $key
        ) {
            if (
                isset(
                    $data[$key]
                )
                &&
                is_scalar(
                    $data[$key]
                )
            ) {
                return (string)
                    $data[$key];
            }
        }

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Fallback Display Name
    |--------------------------------------------------------------------------
    */

    private function fallbackEntityDisplayName(
        AtsAuditLog $auditLog
    ): string {
        $entityType =
            str_replace(
                '_',
                ' ',
                $auditLog
                    ->entity_type
            );

        return ucwords(
            $entityType
        )
        . ' #'
        . $auditLog
            ->entity_id;
    }
}