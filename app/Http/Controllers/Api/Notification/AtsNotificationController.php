<?php

namespace App\Http\Controllers\Api\Notification;

use App\Http\Controllers\Controller;
use App\Models\AtsNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AtsNotificationController extends Controller
{
    public function index(Request $request)
    {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $validator = Validator::make(
                $request->all(),
                [
                    'is_read' => [
                        'nullable',
                        'boolean',
                    ],

                    'module' => [
                        'nullable',
                        'string',
                        'max:100',
                    ],

                    'type' => [
                        'nullable',
                        'string',
                        'max:100',
                    ],

                    'search' => [
                        'nullable',
                        'string',
                        'max:255',
                    ],

                    'sort_by' => [
                        'nullable',
                        'in:new_to_old,old_to_new',
                    ],

                    'page' => [
                        'nullable',
                        'integer',
                        'min:1',
                    ],

                    'per_page' => [
                        'nullable',
                        'integer',
                        'min:1',
                        'max:100',
                    ],
                ]
            );

            if ($validator->fails()) {
                return response()->json(
                    data_res(
                        201,
                        Config::get('api_messages.invalid'),
                        $validator->errors()
                    ),
                    201
                );
            }

            $query =
                AtsNotification::query()
                    ->with([
                        'creator:id,first_name,last_name,email',
                    ])
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    );

            if ($request->filled('is_read')) {
                $query->where(
                    'is_read',
                    $request->boolean('is_read')
                );
            }

            if ($request->filled('module')) {
                $query->where(
                    'module',
                    $request->module
                );
            }

            if ($request->filled('type')) {
                $query->where(
                    'type',
                    $request->type
                );
            }

            if ($request->filled('search')) {
                $search =
                    trim(
                        $request->search
                    );

                $query->where(
                    function ($q) use ($search) {
                        $q->where(
                            'title',
                            'like',
                            '%' . $search . '%'
                        )
                            ->orWhere(
                                'message',
                                'like',
                                '%' . $search . '%'
                            )
                            ->orWhere(
                                'module',
                                'like',
                                '%' . $search . '%'
                            )
                            ->orWhere(
                                'type',
                                'like',
                                '%' . $search . '%'
                            );
                    }
                );
            }

            if (
                $request->input(
                    'sort_by',
                    'new_to_old'
                ) === 'old_to_new'
            ) {
                $query->orderBy(
                    'id',
                    'asc'
                );
            } else {
                $query->orderBy(
                    'id',
                    'desc'
                );
            }

            $perPage =
                (int) $request->input(
                    'per_page',
                    10
                );

            $notifications =
                $query->paginate(
                    $perPage
                );

            $notifications
                ->getCollection()
                ->transform(
                    function ($notification) {

                        return [
                            'id' =>
                                (int) $notification->id,

                            'organization_id' =>
                                $notification->organization_id
                                    ? (int) $notification->organization_id
                                    : null,

                            'user_id' =>
                                (int) $notification->user_id,

                            'created_by' =>
                                $notification->created_by
                                    ? (int) $notification->created_by
                                    : null,

                            'created_by_user' =>
                                $notification->creator
                                    ? [
                                        'id' =>
                                            (int) $notification->creator->id,

                                        'name' =>
                                            trim(
                                                (
                                                    $notification->creator->first_name
                                                    ?? ''
                                                )
                                                .
                                                ' '
                                                .
                                                (
                                                    $notification->creator->last_name
                                                    ?? ''
                                                )
                                            ),

                                        'email' =>
                                            $notification->creator->email,
                                    ]
                                    : null,

                            'module' =>
                                $notification->module,

                            'process' =>
                                $notification->process,

                            'type' =>
                                $notification->type,

                            'title' =>
                                $notification->title,

                            'message' =>
                                $notification->message,

                            'entity_type' =>
                                $notification->entity_type,

                            'entity_id' =>
                                $notification->entity_id
                                    ? (int) $notification->entity_id
                                    : null,

                            'data' =>
                                $notification->data,

                            'redirect_data' =>
                                $notification->redirect_data,

                            'is_read' =>
                                (bool) $notification->is_read,

                            'read_at' =>
                                optional(
                                    $notification->read_at
                                )->format(
                                    'Y-m-d H:i:s'
                                ),

                            'created_at' =>
                                optional(
                                    $notification->created_at
                                )->format(
                                    'Y-m-d H:i:s'
                                ),
                        ];
                    }
                );

            $masterBaseQuery =
                AtsNotification::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    );

            $totalCount =
                (clone $masterBaseQuery)
                    ->count();

            $unreadCount =
                (clone $masterBaseQuery)
                    ->where(
                        'is_read',
                        false
                    )
                    ->count();

            $readCount =
                (clone $masterBaseQuery)
                    ->where(
                        'is_read',
                        true
                    )
                    ->count();

            $moduleMaster =
                (clone $masterBaseQuery)
                    ->whereNotNull(
                        'module'
                    )
                    ->where(
                        'module',
                        '!=',
                        ''
                    )
                    ->select(
                        'module'
                    )
                    ->distinct()
                    ->orderBy(
                        'module'
                    )
                    ->pluck(
                        'module'
                    )
                    ->map(
                        function ($module) {
                            return [
                                'id' =>
                                    $module,

                                'name' =>
                                    ucwords(
                                        str_replace(
                                            [
                                                '_',
                                                '-',
                                            ],
                                            ' ',
                                            $module
                                        )
                                    ),
                            ];
                        }
                    )
                    ->values();

            $processMaster =
                (clone $masterBaseQuery)
                    ->whereNotNull(
                        'process'
                    )
                    ->where(
                        'process',
                        '!=',
                        ''
                    )
                    ->select(
                        'process'
                    )
                    ->distinct()
                    ->orderBy(
                        'process'
                    )
                    ->pluck(
                        'process'
                    )
                    ->map(
                        function ($process) {
                            return [
                                'id' =>
                                    $process,

                                'name' =>
                                    ucwords(
                                        str_replace(
                                            [
                                                '_',
                                                '-',
                                            ],
                                            ' ',
                                            $process
                                        )
                                    ),
                            ];
                        }
                    )
                    ->values();

            $typeMaster =
                (clone $masterBaseQuery)
                    ->whereNotNull(
                        'type'
                    )
                    ->where(
                        'type',
                        '!=',
                        ''
                    )
                    ->select(
                        'type'
                    )
                    ->distinct()
                    ->orderBy(
                        'type'
                    )
                    ->pluck(
                        'type'
                    )
                    ->map(
                        function ($type) {
                            return [
                                'id' =>
                                    $type,

                                'name' =>
                                    ucwords(
                                        str_replace(
                                            [
                                                '_',
                                                '-',
                                            ],
                                            ' ',
                                            $type
                                        )
                                    ),
                            ];
                        }
                    )
                    ->values();

            $readStatusMaster = [
                [
                    'id' =>
                        'all',

                    'name' =>
                        'All Notifications',
                ],
                [
                    'id' =>
                        0,

                    'name' =>
                        'Unread',
                ],
                [
                    'id' =>
                        1,

                    'name' =>
                        'Read',
                ],
            ];

            $sortMaster = [
                [
                    'id' =>
                        'new_to_old',

                    'name' =>
                        'New to Old',
                ],
                [
                    'id' =>
                        'old_to_new',

                    'name' =>
                        'Old to New',
                ],
            ];

            return response()->json(
                data_res(
                    200,
                    'Notifications fetched successfully.',
                    [
                        'summary' => [
                            'total_count' =>
                                $totalCount,

                            'unread_count' =>
                                $unreadCount,

                            'read_count' =>
                                $readCount,
                        ],

                        'master_data' => [
                            'modules' =>
                                $moduleMaster,

                            'processes' =>
                                $processMaster,

                            'types' =>
                                $typeMaster,

                            'read_statuses' =>
                                $readStatusMaster,

                            'sort_by' =>
                                $sortMaster,
                        ],

                        'notifications' =>
                            $notifications,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS notification list error: ' .
                $e->getMessage(),
                [
                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    public function unreadCount(Request $request)
    {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $unreadCount =
                AtsNotification::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'is_read',
                        false
                    )
                    ->count();

            return response()->json(
                data_res(
                    200,
                    'Unread notification count fetched successfully.',
                    [
                        'unread_count' =>
                            $unreadCount,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS unread notification count error: ' .
                $e->getMessage(),
                [
                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    public function markAsRead(
        Request $request,
        $id
    ) {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $notification =
                AtsNotification::query()
                    ->where(
                        'id',
                        $id
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->first();

            if (! $notification) {
                return response()->json(
                    data_res(
                        404,
                        'Notification not found.',
                        null
                    ),
                    404
                );
            }

            if (! $notification->is_read) {
                $notification->update([
                    'is_read' =>
                        true,

                    'read_at' =>
                        now(),
                ]);
            }

            return response()->json(
                data_res(
                    200,
                    'Notification marked as read successfully.',
                    [
                        'id' =>
                            (int) $notification->id,

                        'is_read' =>
                            true,

                        'read_at' =>
                            optional(
                                $notification->fresh()->read_at
                            )->format(
                                'Y-m-d H:i:s'
                            ),

                        'redirect_data' =>
                            $notification->redirect_data,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS mark notification read error: ' .
                $e->getMessage(),
                [
                    'notification_id' =>
                        $id,

                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    public function markAllAsRead(
        Request $request
    ) {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $updatedCount =
                AtsNotification::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'is_read',
                        false
                    )
                    ->update([
                        'is_read' =>
                            true,

                        'read_at' =>
                            now(),
                    ]);

            return response()->json(
                data_res(
                    200,
                    'All notifications marked as read successfully.',
                    [
                        'updated_count' =>
                            (int) $updatedCount,

                        'unread_count' =>
                            0,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS mark all notifications read error: ' .
                $e->getMessage(),
                [
                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    public function destroy(
        Request $request,
        $id
    ) {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $notification =
                AtsNotification::query()
                    ->where(
                        'id',
                        $id
                    )
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->first();

            if (! $notification) {
                return response()->json(
                    data_res(
                        404,
                        'Notification not found.',
                        null
                    ),
                    404
                );
            }

            $notification->delete();

            return response()->json(
                data_res(
                    200,
                    'Notification deleted successfully.',
                    null
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS delete notification error: ' .
                $e->getMessage(),
                [
                    'notification_id' =>
                        $id,

                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    public function clearRead(
        Request $request
    ) {
        try {
            $user = $request->user();

            $organizationId =
                $user->organization_id
                ?? 1;

            $deletedCount =
                AtsNotification::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'is_read',
                        true
                    )
                    ->delete();

            return response()->json(
                data_res(
                    200,
                    'Read notifications cleared successfully.',
                    [
                        'deleted_count' =>
                            (int) $deletedCount,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {

            Log::error(
                'ATS clear read notifications error: ' .
                $e->getMessage(),
                [
                    'user_id' =>
                        $request->user()->id
                        ?? null,

                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    Config::get(
                        'api_messages.went_wrong'
                    ),
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }
}
