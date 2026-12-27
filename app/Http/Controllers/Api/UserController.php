<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Services\UserAvatarService;
use App\Models\User;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use App\Mail\UserCredentialsMail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;

class UserController extends Controller
{
    // 
    public function index(Request $request)
{
    abort_unless($request->user()->can('users.view'), 403);

    $visibleUserIds = $request->user()->visibleUserIds();

    $users = User::query()
        ->with([
            'roles',
            'departments',
            'organization',
            'workassistRecruiterMapping'
        ])
        ->whereIn('id', $visibleUserIds)
        ->where('id', '!=', $request->user()->id)

        ->when($request->search, function ($query, $search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) LIKE ?",
                        ["%{$search}%"]
                    )
                 ->orWhere('email', 'like', "%{$search}%")
->when(
    preg_match('/^[0-9]{10}$/D', trim((string) $search)) === 1,
    function ($mobileQuery) use ($search) {
        $mobileQuery->orWhere(
            'mobile_number',
            '=',
            trim((string) $search)
        );
    }
);
            });
        })

        ->when($request->filled('name'), function ($query) use ($request) {
            $name = $request->name;

            $query->where(function ($q) use ($name) {
                $q->where('first_name', 'like', "%{$name}%")
                    ->orWhere('last_name', 'like', "%{$name}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) LIKE ?",
                        ["%{$name}%"]
                    );
            });
        })

        ->when($request->department_id, function ($query, $departmentIds) {
            $query->whereHas('departments', function ($q) use ($departmentIds) {
                $q->whereIn(
                    'departments.id',
                    (array) $departmentIds
                );
            });
        })

        ->when($request->status, function ($query, $status) {
            $query->where('status', $status);
        })

        ->latest()
        ->paginate($request->get('per_page', 50));
$users->getCollection()->transform(function ($user) {
    $user->setAttribute(
        'profile_image',
        app(UserAvatarService::class)->cachedAvatarUrl($user)
    );

    return $user;
});
    return response()->json($users);
}
    
 public function workassistRecruiters(Request $request)
{
    try {

        $url = env(
            'WORKASSIST_ATS_RECRUITERS_URL',
            'https://web.workassist.in/api/v1/ats-recruiters'
        );

        $authKey = env('WORKASSIST_ATS_AUTH_KEY');

        $queryParams = [];

        /*
        |--------------------------------------------------------------------------
        | Recruiter ID Passed
        |--------------------------------------------------------------------------
        | If recruiter_id is passed, Workassist API will return
        | selected recruiter details.
        |--------------------------------------------------------------------------
        */

        if ($request->filled('recruiter_id')) {

            if (
                !is_numeric($request->recruiter_id) ||
                (int) $request->recruiter_id <= 0
            ) {
                return response()->json([
                    'status' => 422,
                    'message' => 'Invalid recruiter id.',
                    'data' => null,
                ], 422);
            }

            $queryParams['recruiter_id'] = (int) $request->recruiter_id;
        }

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {
            $queryParams['search'] = trim($request->search);
        }

        /*
        |--------------------------------------------------------------------------
        | Call Workassist API
        |--------------------------------------------------------------------------
        */

        $response = Http::withHeaders([
            'authkey' => $authKey,
            'Accept' => 'application/json',
        ])
        ->timeout(20)
        ->get($url, $queryParams);

        $responseData = $response->json();

        Log::info('Workassist recruiters API response', [
            'recruiter_id' => $request->recruiter_id,
            'status_code' => $response->status(),
            'response' => $responseData,
        ]);

        /*
        |--------------------------------------------------------------------------
        | Workassist API Error
        |--------------------------------------------------------------------------
        */

        if (!$response->successful()) {

            return response()->json([
                'status' => $response->status(),
                'message' => $responseData['message']
                    ?? 'Unable to fetch recruiter data from Workassist.',
                'data' => $responseData['data'] ?? null,
            ], $response->status());
        }

        /*
        |--------------------------------------------------------------------------
        | Remove Recruiters Already Mapped In ATS
        |--------------------------------------------------------------------------
        */

        $mappedRecruiterIds =
            AtsUserRecruiterMapping::query()
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->whereNotNull(
                    'external_recruiter_id'
                )
                ->pluck(
                    'external_recruiter_id'
                )
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->toArray();

        $recruiterData =
            $responseData['data']
            ?? null;

        if (
            is_array($recruiterData)
        ) {

            if (
                isset(
                    $recruiterData['recruiters']
                )
                &&
                is_array(
                    $recruiterData['recruiters']
                )
            ) {

                $recruiterData['recruiters'] =
                    array_values(
                        array_filter(
                            $recruiterData['recruiters'],
                            function ($recruiter) use ($mappedRecruiterIds) {

                                $recruiterId =
                                    (int) (
                                        $recruiter['recruiter_id']
                                        ??
                                        $recruiter['id']
                                        ??
                                        0
                                    );

                                return ! in_array(
                                    $recruiterId,
                                    $mappedRecruiterIds,
                                    true
                                );
                            }
                        )
                    );

            } else {

                $recruiterData =
                    array_values(
                        array_filter(
                            $recruiterData,
                            function ($recruiter) use ($mappedRecruiterIds) {

                                if (
                                    ! is_array($recruiter)
                                ) {
                                    return true;
                                }

                                $recruiterId =
                                    (int) (
                                        $recruiter['recruiter_id']
                                        ??
                                        $recruiter['id']
                                        ??
                                        0
                                    );

                                return ! in_array(
                                    $recruiterId,
                                    $mappedRecruiterIds,
                                    true
                                );
                            }
                        )
                    );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Return Same Workassist Response
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'status' => $responseData['status'] ?? 200,
            'message' => $responseData['message']
                ?? 'Recruiter data fetched successfully.',
            'data' => $recruiterData,
        ], 200);

    } catch (\Throwable $e) {

        Log::error('Workassist recruiters API error', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'status' => 500,
            'message' => 'Unable to connect with Workassist.',
            'data' => null,
        ], 500);
    }
}

    private function validDateTimeOrNull($value)
    {
        try {
            if (empty($value)) {
                return null;
            }

            if (
                str_starts_with((string) $value, '-') ||
                str_contains((string) $value, '-000001')
            ) {
                return null;
            }

            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

public function show(Request $request, User $user)
{
    abort_unless(
        $request->user()->can('users.view'),
        403
    );

    abort_unless(
        in_array(
            $user->id,
            $request->user()->visibleUserIds()
        )
        &&
        $user->id !== $request->user()->id,
        403
    );

    $userData =
        $user->load([
            'roles',
            'departments',
            'organization',
            'workassistRecruiterMapping',
        ]);
        $userData->setAttribute(
    'profile_image',
    app(UserAvatarService::class)->cachedAvatarUrl($userData)
);

    $auditLog = null;

    if (
        $request->user()->hasRole(
            'super-admin'
        )
    ) {
        $auditLog =
            AuditLogService::getEntityLog(
                organizationId:
                    $user->organization_id
                    ?? 1,

                module:
                    'users',

                entityType:
                    'user',

                entityId:
                    $user->id
            );
    }

    return response()->json([
        'user' =>
            $userData,

        'audit_log' =>
            $auditLog,
    ]);
}



public function store(StoreUserRequest $request)
{
    /*
    |--------------------------------------------------------------------------
    | Validated Data
    |--------------------------------------------------------------------------
    |
    | Frontend password is already removed by StoreUserRequest.
    |
    */

    $data = $request->validated();

    /*
    |--------------------------------------------------------------------------
    | Auto Generate Password
    |--------------------------------------------------------------------------
    */

   $plainPassword = $request->filled('password')
    ? $request->input('password')
    : ucfirst(
        strtolower(trim($data['first_name'] ?? 'User'))
    ) . '@123';

$data['password'] = Hash::make($plainPassword);
    /*
    |--------------------------------------------------------------------------
    | Avatar
    |--------------------------------------------------------------------------
    */

    if ($request->hasFile('avatar')) {
        $data['avatar'] =
            $request->file('avatar')
                ->store('avatars', 'public');
    }

    /*
    |--------------------------------------------------------------------------
    | Role / Department / Organization
    |--------------------------------------------------------------------------
    */

    $roles = $data['role'];

    $data['organization_id'] =
        $data['organization_id'] ?? 1;

    $departments =
        $data['department_id'] ?? [];

    $data['created_by'] =
        auth()->id();

    unset(
        $data['role'],
        $data['department_id']
    );

    /*
    |--------------------------------------------------------------------------
    | Check Recruiter In Workassist First
    |--------------------------------------------------------------------------
    */

    try {

        $url = env(
            'WORKASSIST_ATS_RECRUITER_CHECK_URL',
            'https://web.workassist.in/api/v1/ats-recruiter-check'
        );

        $authKey = env(
            'WORKASSIST_ATS_AUTH_KEY',
            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
        );

        $response = Http::withHeaders([
            'authkey' => $authKey,
            'Accept' => 'application/json',
        ])->post($url, [
            'email' =>
                $data['email'] ?? null,

            'mobile_number' =>
                $data['mobile_number'] ?? null,
        ]);

        $responseData =
            $response->json();

        \Log::info(
            'Workassist recruiter check store response',
            [
                'status_code' =>
                    $response->status(),

                'body' =>
                    $response->body(),

                'json' =>
                    $responseData,
            ]
        );

        if (
            ! $response->successful()
            ||
            (int) (
                $responseData['status'] ?? 0
            ) !== 200
            ||
            empty(
                $responseData['data']
            )
        ) {

            return response()->json([
                'status' => 403,

                'message' =>
                    $responseData['message']
                    ??
                    'First create account in Workassist as a recruiter to use ATS system.',

                'data' => null,
            ], 403);
        }

        $recruiter =
            $responseData['data'];

        /*
        |--------------------------------------------------------------------------
        | Prevent Duplicate ATS Account
        |--------------------------------------------------------------------------
        */

        $existingAtsUser =
            User::query()
                ->where(
                    'email',
                    $data['email']
                )
                ->orWhere(
                    'mobile_number',
                    $data['mobile_number']
                )
                ->first();

        if (
            $existingAtsUser
        ) {
            return response()->json([
                'status' => 409,

                'message' =>
                    'This account is already registered in ATS.',

                'data' => null,
            ], 409);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Workassist Recruiter Eligibility
        |--------------------------------------------------------------------------
        */

        $requestedEmail =
            strtolower(
                trim(
                    (string) (
                        $data['email']
                        ?? ''
                    )
                )
            );

        $requestedMobile =
            preg_replace(
                '/\\D+/',
                '',
                (string) (
                    $data['mobile_number']
                    ?? ''
                )
            );

        $workassistEmail =
            strtolower(
                trim(
                    (string) (
                        $recruiter['email']
                        ?? ''
                    )
                )
            );

        $workassistMobile =
            preg_replace(
                '/\\D+/',
                '',
                (string) (
                    $recruiter['mobile_number']
                    ?? ''
                )
            );

        $workassistRecruiterId =
            (int) (
                $recruiter['recruiter_id']
                ?? 0
            );

        if (
            empty($workassistRecruiterId)
            ||
            ! isset($recruiter['status_id'])
            ||
            ! isset($recruiter['is_mandatory_completed'])
            ||
            (int) $recruiter['is_mandatory_completed'] !== 1
            ||
            empty($workassistEmail)
            ||
            empty($workassistMobile)
            ||
            $requestedEmail !== $workassistEmail
            ||
            $requestedMobile !== $workassistMobile
            ||
            !(
                str_ends_with(
                    $workassistEmail,
                    '@wtgconsultants.in'
                )
                ||
                str_ends_with(
                    $workassistEmail,
                    '@workassist.in'
                )
            )
        ) {
            return response()->json([
                'status' => 403,

                'message' =>
                    'This account is not allowed to use this system.',

                'data' => null,
            ], 403);
        }

        $existingWorkassistMapping =
            AtsUserRecruiterMapping::query()
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->where(
                    'external_recruiter_id',
                    $workassistRecruiterId
                )
                ->first();

        if (
            $existingWorkassistMapping
        ) {
            return response()->json([
                'status' => 409,

                'message' =>
                    'This Workassist account is already registered in ATS.',

                'data' => null,
            ], 409);
        }

    } catch (\Throwable $e) {

        \Log::error(
            'Workassist recruiter check error: '
            . $e->getMessage()
        );

        return response()->json([
            'status' => 500,

            'message' =>
                'Unable to verify recruiter with Workassist.',

            'data' => null,
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | Workassist Verification Dates
    |--------------------------------------------------------------------------
    */

    $data['email_verified_at'] =
        $this->validDateTimeOrNull(
            $recruiter['email_verified_at']
            ?? null
        );

    $data['mobile_verified_at'] =
        $this->validDateTimeOrNull(
            $recruiter['mobile_verified_at']
            ?? null
        );

    /*
    |--------------------------------------------------------------------------
    | Create ATS User
    |--------------------------------------------------------------------------
    */

    $user = User::create($data);

    /*
    |--------------------------------------------------------------------------
    | Assign Role
    |--------------------------------------------------------------------------
    */

    $user->syncRoles($roles);

    /*
    |--------------------------------------------------------------------------
    | Assign Departments
    |--------------------------------------------------------------------------
    */

    $user->departments()
        ->sync($departments);

    /*
    |--------------------------------------------------------------------------
    | Create Workassist Mapping
    |--------------------------------------------------------------------------
    */

    $workassistMapping =
        AtsUserRecruiterMapping::updateOrCreate(
            [
                'ats_user_id' =>
                    $user->id,

                'external_platform' =>
                    'workassist',
            ],
            [
                'organization_id' =>
                    $user->organization_id,

                'external_recruiter_id' =>
                    $recruiter['recruiter_id']
                    ?? null,

                'external_email' =>
                    $recruiter['email']
                    ?? $user->email,

                'external_mobile' =>
                    $recruiter['mobile_number']
                    ?? $user->mobile_number,

                'external_auth_key' =>
                    $recruiter['auth_key']
                    ?? null,

                'is_active' =>
                    (int) ($recruiter['status_id'] ?? 0) === 52,
            ]
        );

    /*
    |--------------------------------------------------------------------------
    | Sync ATS User Status To Workassist Recruiter
    |--------------------------------------------------------------------------
    */

    $workassistMapping =
        AtsUserRecruiterMapping::query()
            ->where(
                'ats_user_id',
                $user->id
            )
            ->where(
                'external_platform',
                'workassist'
            )
            ->first();

    if (
        $workassistMapping
        &&
        ! empty(
            $workassistMapping->external_recruiter_id
        )
    ) {
        try {

            $workassistStatusId =
                $user->status === 'active'
                    ? 52
                    : 53;

            $statusResponse =
                Http::withHeaders([
                    'authkey' =>
                        env('WORKASSIST_ATS_AUTH_KEY'),

                    'Accept' =>
                        'application/json',
                ])->post(
                    rtrim(
                        env('WORKASSIST_API_URL'),
                        '/'
                    )
                    . '/api/v1/ats/recruiter-status-update',
                    [
                        'recruiter_id' =>
                            (int) $workassistMapping
                                ->external_recruiter_id,

                        'status_id' =>
                            $workassistStatusId,
                    ]
                );

            \Log::info(
                'Workassist recruiter status update response during ATS user create',
                [
                    'ats_user_id' =>
                        $user->id,

                    'recruiter_id' =>
                        (int) $workassistMapping
                            ->external_recruiter_id,

                    'status_id' =>
                        $workassistStatusId,

                    'http_status' =>
                        $statusResponse->status(),

                    'response' =>
                        $statusResponse->json(),
                ]
            );

        } catch (\Throwable $e) {

            \Log::error(
                'Workassist recruiter status update error during ATS user create',
                [
                    'ats_user_id' =>
                        $user->id,

                    'recruiter_id' =>
                        (int) $workassistMapping
                            ->external_recruiter_id,

                    'error' =>
                        $e->getMessage(),
                ]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Audit Log
    |--------------------------------------------------------------------------
    */

    AuditLogService::log(
        module: 'users',
        entityType: 'user',
        entityId: $user->id,
        action: 'created',
        actor: $request->user(),
        data: [
            'user' => [
                'ats_user_id' =>
                    $user->id,

                'workassist_user_id' =>
                    $workassistMapping
                        ->external_recruiter_id
                    ?? null,

                'name' =>
                    trim(
                        ($user->first_name ?? '') .
                        ' ' .
                        ($user->last_name ?? '')
                    ),

                'email' =>
                    $user->email,

                'mobile_country_code' =>
                    $user->mobile_country_code,

                'mobile_number' =>
                    $user->mobile_number,

                'status' =>
                    $user->status,

                'roles' =>
                    collect($roles)
                        ->values()
                        ->toArray(),

                'department_ids' =>
                    collect($departments)
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->values()
                        ->toArray(),
            ],
        ],
        organizationId:
            $user->organization_id
    );


    /*
    |--------------------------------------------------------------------------
    | User Created Notification
    |--------------------------------------------------------------------------
    |
    | Notification recipients follow ROLE hierarchy only.
    | Example:
    | Team Leader 2 -> Unit Head 1 -> Center Head -> Super Admin.
    | Users from sibling branches such as Team Leader 1 are not notified.
    |
    */

    $notificationUser =
        $user->fresh()
            ->load([
                'roles',
                'departments',
                'organization',
                'workassistRecruiterMapping',
            ]);

    $notificationRoleNames =
        $notificationUser
            ->roles
            ->pluck('name')
            ->values()
            ->toArray();

    $notificationRoleText =
        collect($notificationRoleNames)
            ->implode(', ');

    $notificationUserName =
        trim(
            ($notificationUser->first_name ?? '') .
            ' ' .
            ($notificationUser->last_name ?? '')
        );

    /*
    |--------------------------------------------------------------------------
    | Notification For Newly Created User
    |--------------------------------------------------------------------------
    */

    AtsNotificationService::send(
        userId:
            (int) $notificationUser->id,

        module:
            'users',

        process:
            'user_management',

        type:
            'user_created',

        title:
            'ATS Account Created',

        message:
            'Your ATS account has been created successfully' .
            (
                $notificationRoleText !== ''
                    ? ' with role ' . $notificationRoleText . '.'
                    : '.'
            ),

        entityType:
            'user',

        entityId:
            (int) $notificationUser->id,

        data: [
            'user_id' =>
                (int) $notificationUser->id,

            'user_name' =>
                $notificationUserName,

            'roles' =>
                $notificationRoleNames,

            'created_by' =>
                $request->user()->id,
        ],

        redirectData: [
            'module' =>
                'users',

            'screen' =>
                'my_profile',

            'user_id' =>
                (int) $notificationUser->id,
        ],

        organizationId:
            $notificationUser->organization_id,

        createdBy:
            $request->user()->id
    );

    /*
    |--------------------------------------------------------------------------
    | Notification For Parent Role Hierarchy + Super Admin
    |--------------------------------------------------------------------------
    */

    $hierarchyNotificationUserIds =
        $this->userHierarchyNotificationRecipientIds(
            $notificationUser,
            false
        );

    AtsNotificationService::sendToUsers(
        userIds:
            $hierarchyNotificationUserIds,

        module:
            'users',

        process:
            'user_management',

        type:
            'user_created',

        title:
            'New User Added',

        message:
            $notificationUserName .
            ' has been added' .
            (
                $notificationRoleText !== ''
                    ? ' with role ' . $notificationRoleText . '.'
                    : '.'
            ),

        entityType:
            'user',

        entityId:
            (int) $notificationUser->id,

        data: [
            'user_id' =>
                (int) $notificationUser->id,

            'user_name' =>
                $notificationUserName,

            'roles' =>
                $notificationRoleNames,

            'created_by' =>
                $request->user()->id,
        ],

        redirectData: [
            'module' =>
                'users',

            'screen' =>
                'user_preview',

            'user_id' =>
                (int) $notificationUser->id,
        ],

        organizationId:
            $notificationUser->organization_id,

        createdBy:
            $request->user()->id
    );

    /*
    |--------------------------------------------------------------------------
    | Send Generated Password Mail
    |--------------------------------------------------------------------------
    */

    try {

        $loginUrl = env(
            'ATS_LOGIN_URL',
            config('app.url') . '/login'
        );

        Mail::to(
            $user->email
        )->send(
            new UserCredentialsMail(
                $user,
                $plainPassword,
                $loginUrl
            )
        );

        /*
        |--------------------------------------------------------------------------
        | Successful Mail Log
        |--------------------------------------------------------------------------
        */

        \Log::info(
            'User credentials mail sent successfully',
            [
                'user_id' =>
                    $user->id,

                'email' =>
                    $user->email,
            ]
        );

    } catch (\Throwable $e) {

        /*
        |--------------------------------------------------------------------------
        | Mail Failure Log
        |--------------------------------------------------------------------------
        */

        \Log::error(
            'User credentials mail failed',
            [
                'user_id' =>
                    $user->id,

                'email' =>
                    $user->email,

                'error' =>
                    $e->getMessage(),
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

    $freshUser =
        $user->fresh();

    return response()->json([
        'message' =>
            'User created successfully.',

        'user' =>
            $freshUser->load([
                'roles',
                'departments',
                'organization',
                'workassistRecruiterMapping',
            ]),
    ], 201);
}

public function update(
    UpdateUserRequest $request,
    User $user
) {
    abort_unless(
        in_array(
            $user->id,
            $request->user()->visibleUserIds()
        ),
        403
    );

    /*
    |--------------------------------------------------------------------------
    | Audit Old State
    |--------------------------------------------------------------------------
    */

    $user->load([
        'roles',
        'departments',
        'workassistRecruiterMapping',
    ]);

    $auditOldState = [
        'first_name' =>
            $user->first_name,

        'last_name' =>
            $user->last_name,

        'email' =>
            $user->email,

        'mobile_country_code' =>
            $user->mobile_country_code,

        'mobile_number' =>
            $user->mobile_number,

        'status' =>
            $user->status,

        'roles' =>
            $user->roles
                ->pluck('name')
                ->values()
                ->toArray(),

        'department_ids' =>
            $user->departments
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->values()
                ->toArray(),

        'workassist_user_id' =>
            optional(
                $user->workassistRecruiterMapping
            )->external_recruiter_id,
    ];

    $oldUserStatus =
        $user->status;

    /*
    |--------------------------------------------------------------------------
    | Validated Data
    |--------------------------------------------------------------------------
    |
    | Password is removed by UpdateUserRequest.
    |
    */

    $data = $request->validated();
    /*
|--------------------------------------------------------------------------
| Update Password Only When Provided
|--------------------------------------------------------------------------
*/

if ($request->filled('password')) {
    $data['password'] = Hash::make(
        $request->input('password')
    );
} else {
    unset($data['password']);
}

    /*
    |--------------------------------------------------------------------------
    | Existing Workassist Mapping Required
    |--------------------------------------------------------------------------
    */

    $existingWorkassistMapping =
        AtsUserRecruiterMapping::query()
            ->where(
                'ats_user_id',
                $user->id
            )
            ->where(
                'external_platform',
                'workassist'
            )
            ->whereNotNull(
                'external_recruiter_id'
            )
            ->first();

    if (
        ! $existingWorkassistMapping
    ) {
        return response()->json([
            'status' => 403,

            'message' =>
                'This account is not allowed to use this system.',

            'data' => null,
        ], 403);
    }

    /*
    |--------------------------------------------------------------------------
    | Avatar
    |--------------------------------------------------------------------------
    */

    if ($request->hasFile('avatar')) {

        if ($user->avatar) {
            Storage::disk('public')
                ->delete($user->avatar);
        }

        $data['avatar'] =
            $request->file('avatar')
                ->store(
                    'avatars',
                    'public'
                );
    }

    /*
    |--------------------------------------------------------------------------
    | Organization
    |--------------------------------------------------------------------------
    */

    $data['organization_id'] =
        $data['organization_id']
        ??
        $user->organization_id
        ??
        1;

    /*
    |--------------------------------------------------------------------------
    | Roles / Departments
    |--------------------------------------------------------------------------
    */

    $roles =
        $data['role']
        ?? null;

    $departments =
        $data['department_id']
        ?? null;

    unset(
        $data['role'],
        $data['department_id']
    );

    /*
    |--------------------------------------------------------------------------
    | Validate Workassist Recruiter Eligibility Before Update
    |--------------------------------------------------------------------------
    */

    try {

        $url = env(
            'WORKASSIST_ATS_RECRUITER_CHECK_URL',
            'https://web.workassist.in/api/v1/ats-recruiter-check'
        );

        $authKey = env(
            'WORKASSIST_ATS_AUTH_KEY',
            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
        );

        $eligibilityResponse = Http::withHeaders([
            'authkey' => $authKey,
            'Accept' => 'application/json',
        ])->post($url, [
            'email' =>
                $data['email']
                ?? $user->email,

            'mobile_number' =>
                $data['mobile_number']
                ?? $user->mobile_number,
        ]);

        $eligibilityResponseData =
            $eligibilityResponse->json();

        if (
            ! $eligibilityResponse->successful()
            ||
            (int) (
                $eligibilityResponseData['status'] ?? 0
            ) !== 200
            ||
            empty(
                $eligibilityResponseData['data']
            )
        ) {
            return response()->json([
                'status' => 403,

                'message' =>
                    $eligibilityResponseData['message']
                    ??
                    'First create account in Workassist as a recruiter to use ATS system.',

                'data' => null,
            ], 403);
        }

        $eligibleRecruiter =
            $eligibilityResponseData['data'];

        $requestedEmail =
            strtolower(
                trim(
                    (string) (
                        $data['email']
                        ?? $user->email
                    )
                )
            );

        $requestedMobile =
            preg_replace(
                '/\\D+/',
                '',
                (string) (
                    $data['mobile_number']
                    ?? $user->mobile_number
                )
            );

        $workassistEmail =
            strtolower(
                trim(
                    (string) (
                        $eligibleRecruiter['email']
                        ?? ''
                    )
                )
            );

        $workassistMobile =
            preg_replace(
                '/\\D+/',
                '',
                (string) (
                    $eligibleRecruiter['mobile_number']
                    ?? ''
                )
            );

        $workassistRecruiterId =
            (int) (
                $eligibleRecruiter['recruiter_id']
                ?? 0
            );

        if (
            empty($workassistRecruiterId)
            ||
            ! isset($eligibleRecruiter['status_id'])
            ||
            ! isset($eligibleRecruiter['is_mandatory_completed'])
            ||
            (int) $eligibleRecruiter['is_mandatory_completed'] !== 1
            ||
            $workassistRecruiterId !==
                (int) $existingWorkassistMapping
                    ->external_recruiter_id
            ||
            empty($workassistEmail)
            ||
            empty($workassistMobile)
            ||
            $requestedEmail !== $workassistEmail
            ||
            $requestedMobile !== $workassistMobile
            ||
            !(
                str_ends_with(
                    $workassistEmail,
                    '@wtgconsultants.in'
                )
                ||
                str_ends_with(
                    $workassistEmail,
                    '@workassist.in'
                )
            )
        ) {
            return response()->json([
                'status' => 403,

                'message' =>
                    'This account is not allowed to use this system.',

                'data' => null,
            ], 403);
        }

    } catch (\Throwable $e) {

        \Log::error(
            'Workassist recruiter eligibility check error: '
            . $e->getMessage()
        );

        return response()->json([
            'status' => 500,

            'message' =>
                'Unable to verify recruiter with Workassist.',

            'data' => null,
        ], 500);
    }

    /*
    |--------------------------------------------------------------------------
    | Important
    |--------------------------------------------------------------------------
    |
    | Password is not present in $data,
    | therefore existing password remains unchanged.
    |
    */

    $user->update($data);

    /*
    |--------------------------------------------------------------------------
    | Update Workassist Mapping
    |--------------------------------------------------------------------------
    */

    $workassistRecruiterId =
        (int) (
            $eligibleRecruiter['recruiter_id']
            ?? 0
        );

    try {

        $freshUser =
            $user->fresh();

        $url = env(
            'WORKASSIST_ATS_RECRUITER_CHECK_URL',
            'https://web.workassist.in/api/v1/ats-recruiter-check'
        );

        $authKey = env(
            'WORKASSIST_ATS_AUTH_KEY',
            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
        );

        $response =
            Http::withHeaders([
                'authkey' =>
                    $authKey,
            ])->post(
                $url,
                [
                    'email' =>
                        $freshUser->email,

                    'mobile_number' =>
                        $freshUser->mobile_number,
                ]
            );

        if (
            $response->successful()
        ) {

            $responseData =
                $response->json();

            if (
                isset(
                    $responseData['status']
                )
                &&
                $responseData['status']
                    == 200
                &&
                ! empty(
                    $responseData['data']
                )
            ) {

                $recruiter =
                    $responseData['data'];

                $workassistRecruiterId =
                    (int) (
                        $recruiter['recruiter_id']
                        ??
                        $workassistRecruiterId
                        ??
                        0
                    );

                AtsUserRecruiterMapping::updateOrCreate(
                    [
                        'ats_user_id' =>
                            $freshUser->id,

                        'external_platform' =>
                            'workassist',
                    ],
                    [
                        'organization_id' =>
                            $freshUser
                                ->organization_id,

                        'external_recruiter_id' =>
                            $recruiter[
                                'recruiter_id'
                            ]
                            ?? null,

                        'external_email' =>
                            $recruiter[
                                'email'
                            ]
                            ??
                            $freshUser->email,

                        'external_mobile' =>
                            $recruiter[
                                'mobile_number'
                            ]
                            ??
                            $freshUser
                                ->mobile_number,

                        'external_auth_key' =>
                            $recruiter[
                                'auth_key'
                            ]
                            ?? null,

                        'is_active' =>
                            (int) ($recruiter['status_id'] ?? 0) === 52,
                    ]
                );
            }
        }

    } catch (\Throwable $e) {

        \Log::error(
            'Workassist recruiter mapping update error: '
            . $e->getMessage()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sync Roles
    |--------------------------------------------------------------------------
    */

    if ($roles !== null) {
        $user->syncRoles($roles);
    }

    /*
    |--------------------------------------------------------------------------
    | Sync Departments
    |--------------------------------------------------------------------------
    */

    if ($departments !== null) {
        $user->departments()
            ->sync($departments);
    }

    /*
    |--------------------------------------------------------------------------
    | Sync ATS User Status To Workassist Recruiter
    |--------------------------------------------------------------------------
    */

    $statusFreshUser =
        $user->fresh();

    $workassistMapping =
        AtsUserRecruiterMapping::query()
            ->where(
                'ats_user_id',
                $statusFreshUser->id
            )
            ->where(
                'external_platform',
                'workassist'
            )
            ->first();

    if (
        $workassistMapping
        &&
        ! empty(
            $workassistMapping->external_recruiter_id
        )
    ) {
        try {

            $workassistStatusId =
                $statusFreshUser->status === 'active'
                    ? 52
                    : 53;

            $statusResponse =
                Http::withHeaders([
                    'authkey' =>
                        env('WORKASSIST_ATS_AUTH_KEY'),

                    'Accept' =>
                        'application/json',
                ])->post(
                    rtrim(
                        env('WORKASSIST_API_URL'),
                        '/'
                    )
                    . '/api/v1/ats/recruiter-status-update',
                    [
                        'recruiter_id' =>
                            (int) $workassistMapping
                                ->external_recruiter_id,

                        'status_id' =>
                            $workassistStatusId,
                    ]
                );

            \Log::info(
                'Workassist recruiter status update response during ATS user update',
                [
                    'ats_user_id' =>
                        $statusFreshUser->id,

                    'recruiter_id' =>
                        (int) $workassistMapping
                            ->external_recruiter_id,

                    'status_id' =>
                        $workassistStatusId,

                    'http_status' =>
                        $statusResponse->status(),

                    'response' =>
                        $statusResponse->json(),
                ]
            );

        } catch (\Throwable $e) {

            \Log::error(
                'Workassist recruiter status update error during ATS user update',
                [
                    'ats_user_id' =>
                        $statusFreshUser->id,

                    'recruiter_id' =>
                        (int) $workassistMapping
                            ->external_recruiter_id,

                    'error' =>
                        $e->getMessage(),
                ]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Audit New State
    |--------------------------------------------------------------------------
    */

    $auditFreshUser =
        $user->fresh()
            ->load([
                'roles',
                'departments',
                'workassistRecruiterMapping',
            ]);

    $auditNewState = [
        'first_name' =>
            $auditFreshUser->first_name,

        'last_name' =>
            $auditFreshUser->last_name,

        'email' =>
            $auditFreshUser->email,

        'mobile_country_code' =>
            $auditFreshUser
                ->mobile_country_code,

        'mobile_number' =>
            $auditFreshUser
                ->mobile_number,

        'status' =>
            $auditFreshUser->status,

        'roles' =>
            $auditFreshUser
                ->roles
                ->pluck('name')
                ->values()
                ->toArray(),

        'department_ids' =>
            $auditFreshUser
                ->departments
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->values()
                ->toArray(),

        'workassist_user_id' =>
            optional(
                $auditFreshUser
                    ->workassistRecruiterMapping
            )->external_recruiter_id,
    ];

    $changedFields = [];

    foreach (
        $auditNewState as $field =>
        $newValue
    ) {
        $oldValue =
            $auditOldState[$field]
            ?? null;

        if (
            $oldValue !==
            $newValue
        ) {
            $changedFields[$field] = [
                'old' =>
                    $oldValue,

                'new' =>
                    $newValue,
            ];
        }
    }

    if (! empty($changedFields)) {
        AuditLogService::log(
            module: 'users',
            entityType: 'user',
            entityId: $user->id,
            action: 'updated',
            actor: $request->user(),
            data: [
                'user' => [
                    'ats_user_id' =>
                        $auditFreshUser->id,

                    'workassist_user_id' =>
                        optional(
                            $auditFreshUser
                                ->workassistRecruiterMapping
                        )->external_recruiter_id,

                    'name' =>
                        trim(
                            ($auditFreshUser->first_name ?? '') .
                            ' ' .
                            ($auditFreshUser->last_name ?? '')
                        ),
                ],

                'changed_fields' =>
                    $changedFields,
            ],
            organizationId:
                $auditFreshUser
                    ->organization_id
        );


        /*
        |--------------------------------------------------------------------------
        | User Updated Notification
        |--------------------------------------------------------------------------
        */

        $notificationUserName =
            trim(
                ($auditFreshUser->first_name ?? '') .
                ' ' .
                ($auditFreshUser->last_name ?? '')
            );

        $notificationRoleNames =
            $auditFreshUser
                ->roles
                ->pluck('name')
                ->values()
                ->toArray();

        AtsNotificationService::send(
            userId:
                (int) $auditFreshUser->id,

            module:
                'users',

            process:
                'user_management',

            type:
                'user_updated',

            title:
                'ATS Account Updated',

            message:
                'Your ATS account details have been updated.',

            entityType:
                'user',

            entityId:
                (int) $auditFreshUser->id,

            data: [
                'user_id' =>
                    (int) $auditFreshUser->id,

                'user_name' =>
                    $notificationUserName,

                'roles' =>
                    $notificationRoleNames,

                'changed_fields' =>
                    array_keys($changedFields),

                'updated_by' =>
                    $request->user()->id,
            ],

            redirectData: [
                'module' =>
                    'users',

                'screen' =>
                    'my_profile',

                'user_id' =>
                    (int) $auditFreshUser->id,
            ],

            organizationId:
                $auditFreshUser->organization_id,

            createdBy:
                $request->user()->id
        );

        $hierarchyNotificationUserIds =
            $this->userHierarchyNotificationRecipientIds(
                $auditFreshUser,
                false
            );

        AtsNotificationService::sendToUsers(
            userIds:
                $hierarchyNotificationUserIds,

            module:
                'users',

            process:
                'user_management',

            type:
                'user_updated',

            title:
                'User Updated',

            message:
                $notificationUserName .
                ' account details have been updated.',

            entityType:
                'user',

            entityId:
                (int) $auditFreshUser->id,

            data: [
                'user_id' =>
                    (int) $auditFreshUser->id,

                'user_name' =>
                    $notificationUserName,

                'roles' =>
                    $notificationRoleNames,

                'changed_fields' =>
                    array_keys($changedFields),

                'updated_by' =>
                    $request->user()->id,
            ],

            redirectData: [
                'module' =>
                    'users',

                'screen' =>
                    'user_preview',

                'user_id' =>
                    (int) $auditFreshUser->id,
            ],

            organizationId:
                $auditFreshUser->organization_id,

            createdBy:
                $request->user()->id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Response
    |--------------------------------------------------------------------------
    */

    return response()->json([
        'message' =>
            'User updated successfully.',

        'user' =>
            $user->fresh()
                ->load([
                    'roles',
                    'departments',
                    'organization',
                    'workassistRecruiterMapping',
                ]),
    ]);
}


    public function destroy(Request $request, User $user)
    {
        abort_unless($request->user()->can('users.delete'), 403);
        abort_unless(in_array($user->id, $request->user()->visibleUserIds()), 403);

        if ($request->user()->id === $user->id) {
            return response()->json([
                'message' => 'You cannot delete your own account.',
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Audit User State Before Delete
        |--------------------------------------------------------------------------
        */

        $user->load([
            'roles',
            'departments',
            'workassistRecruiterMapping',
        ]);

        $auditDeletedUser = [
            'ats_user_id' =>
                $user->id,

            'workassist_user_id' =>
                optional(
                    $user->workassistRecruiterMapping
                )->external_recruiter_id,

            'name' =>
                trim(
                    ($user->first_name ?? '') .
                    ' ' .
                    ($user->last_name ?? '')
                ),

            'email' =>
                $user->email,

            'mobile_country_code' =>
                $user->mobile_country_code,

            'mobile_number' =>
                $user->mobile_number,

            'status' =>
                $user->status,

            'roles' =>
                $user->roles
                    ->pluck('name')
                    ->values()
                    ->toArray(),

            'department_ids' =>
                $user->departments
                    ->pluck('id')
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->values()
                    ->toArray(),
        ];

        $auditOrganizationId =
            $user->organization_id;

        /*
        |--------------------------------------------------------------------------
        | Notification Recipients Before Delete
        |--------------------------------------------------------------------------
        */

        $deletedUserNotificationRecipientIds =
            $this->userHierarchyNotificationRecipientIds(
                $user,
                false
            );

        if ($user->avatar) {
            Storage::disk('public')->delete($user->avatar);
        }

        $user->delete();

        /*
        |--------------------------------------------------------------------------
        | Audit Log
        |--------------------------------------------------------------------------
        */

        AuditLogService::log(
            module: 'users',
            entityType: 'user',
            entityId: $auditDeletedUser['ats_user_id'],
            action: 'deleted',
            actor: $request->user(),
            data: [
                'user' =>
                    $auditDeletedUser,
            ],
            organizationId:
                $auditOrganizationId
        );

        /*
        |--------------------------------------------------------------------------
        | User Deleted Notification
        |--------------------------------------------------------------------------
        */

        AtsNotificationService::sendToUsers(
            userIds:
                $deletedUserNotificationRecipientIds,

            module:
                'users',

            process:
                'user_management',

            type:
                'user_deleted',

            title:
                'User Deleted',

            message:
                ($auditDeletedUser['name'] ?? 'User') .
                ' has been deleted from ATS.',

            entityType:
                'user',

            entityId:
                (int) $auditDeletedUser['ats_user_id'],

            data: [
                'user_id' =>
                    (int) $auditDeletedUser['ats_user_id'],

                'user_name' =>
                    $auditDeletedUser['name'] ?? null,

                'roles' =>
                    $auditDeletedUser['roles'] ?? [],

                'deleted_by' =>
                    $request->user()->id,
            ],

            redirectData: [
                'module' =>
                    'users',

                'screen' =>
                    'users_list',
            ],

            organizationId:
                $auditOrganizationId,

            createdBy:
                $request->user()->id
        );

        return response()->json([
            'message' => 'User deleted successfully.',
        ]);
    }

    public function assignRole(Request $request, User $user)
    {
        abort_unless($request->user()->can('users.assign_role'), 403);
        abort_unless(in_array($user->id, $request->user()->visibleUserIds()), 403);

        $validated = $request->validate([
            'role' => ['required', 'array'],
            'role.*' => ['required', 'exists:roles,name'],
        ]);

        /*
        |--------------------------------------------------------------------------
        | Audit Old Roles
        |--------------------------------------------------------------------------
        */

        $user->load([
            'roles',
            'workassistRecruiterMapping',
        ]);

        $oldRoles =
            $user->roles
                ->pluck('name')
                ->sort()
                ->values()
                ->toArray();

        $user->syncRoles($validated['role']);

        /*
        |--------------------------------------------------------------------------
        | Audit New Roles
        |--------------------------------------------------------------------------
        */

        $auditFreshUser =
            $user->fresh()
                ->load([
                    'roles',
                    'workassistRecruiterMapping',
                ]);

        $newRoles =
            $auditFreshUser->roles
                ->pluck('name')
                ->sort()
                ->values()
                ->toArray();

        if (
            $oldRoles !==
            $newRoles
        ) {
            AuditLogService::log(
                module: 'users',
                entityType: 'user',
                entityId: $auditFreshUser->id,
                action: 'role_assigned',
                actor: $request->user(),
                data: [
                    'user' => [
                        'ats_user_id' =>
                            $auditFreshUser->id,

                        'workassist_user_id' =>
                            optional(
                                $auditFreshUser
                                    ->workassistRecruiterMapping
                            )->external_recruiter_id,

                        'name' =>
                            trim(
                                ($auditFreshUser->first_name ?? '') .
                                ' ' .
                                ($auditFreshUser->last_name ?? '')
                            ),
                    ],

                    'changed_fields' => [
                        'roles' => [
                            'old' =>
                                $oldRoles,

                            'new' =>
                                $newRoles,
                        ],
                    ],
                ],
                organizationId:
                    $auditFreshUser
                        ->organization_id
            );


            /*
            |--------------------------------------------------------------------------
            | Role Assigned Notification
            |--------------------------------------------------------------------------
            |
            | After role change, notification follows the NEW role hierarchy only.
            | Sibling role branches are not notified.
            |
            */

            $notificationUserName =
                trim(
                    ($auditFreshUser->first_name ?? '') .
                    ' ' .
                    ($auditFreshUser->last_name ?? '')
                );

            $notificationRoleText =
                collect($newRoles)
                    ->implode(', ');

            AtsNotificationService::send(
                userId:
                    (int) $auditFreshUser->id,

                module:
                    'users',

                process:
                    'role_assignment',

                type:
                    'user_role_updated',

                title:
                    'Role Updated',

                message:
                    'Your ATS role has been updated' .
                    (
                        $notificationRoleText !== ''
                            ? ' to ' . $notificationRoleText . '.'
                            : '.'
                    ),

                entityType:
                    'user',

                entityId:
                    (int) $auditFreshUser->id,

                data: [
                    'user_id' =>
                        (int) $auditFreshUser->id,

                    'user_name' =>
                        $notificationUserName,

                    'old_roles' =>
                        $oldRoles,

                    'new_roles' =>
                        $newRoles,

                    'updated_by' =>
                        $request->user()->id,
                ],

                redirectData: [
                    'module' =>
                        'users',

                    'screen' =>
                        'my_profile',

                    'user_id' =>
                        (int) $auditFreshUser->id,
                ],

                organizationId:
                    $auditFreshUser->organization_id,

                createdBy:
                    $request->user()->id
            );

            $hierarchyNotificationUserIds =
                $this->userHierarchyNotificationRecipientIds(
                    $auditFreshUser,
                    false
                );

            AtsNotificationService::sendToUsers(
                userIds:
                    $hierarchyNotificationUserIds,

                module:
                    'users',

                process:
                    'role_assignment',

                type:
                    'user_role_updated',

                title:
                    'User Role Updated',

                message:
                    $notificationUserName .
                    ' role has been updated' .
                    (
                        $notificationRoleText !== ''
                            ? ' to ' . $notificationRoleText . '.'
                            : '.'
                    ),

                entityType:
                    'user',

                entityId:
                    (int) $auditFreshUser->id,

                data: [
                    'user_id' =>
                        (int) $auditFreshUser->id,

                    'user_name' =>
                        $notificationUserName,

                    'old_roles' =>
                        $oldRoles,

                    'new_roles' =>
                        $newRoles,

                    'updated_by' =>
                        $request->user()->id,
                ],

                redirectData: [
                    'module' =>
                        'users',

                    'screen' =>
                        'user_preview',

                    'user_id' =>
                        (int) $auditFreshUser->id,
                ],

                organizationId:
                    $auditFreshUser->organization_id,

                createdBy:
                    $request->user()->id
            );
        }

        return response()->json([
            'message' => 'Role assigned successfully.',
            'user' => $user->fresh()->load(['roles', 'departments']),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | User Notification Recipients By Role Hierarchy
    |--------------------------------------------------------------------------
    |
    | Recipient rules:
    | 1. Parent roles of the user's assigned role(s), recursively.
    | 2. All Super Admin users in the same organization.
    | 3. Optional target user when $includeTargetUser = true.
    |
    | The assigned role itself is intentionally NOT included here, so peers and
    | sibling branches do not receive notifications.
    |
    */

    private function userHierarchyNotificationRecipientIds(
        User $targetUser,
        bool $includeTargetUser = false
    ): array {
        $targetUser->loadMissing('roles');

        $organizationId =
            $targetUser->organization_id
            ?? 1;

        $assignedRoleIds =
            $targetUser
                ->roles
                ->pluck('id')
                ->filter()
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->unique()
                ->values()
                ->toArray();

        $ancestorRoleIds = [];
        $currentRoleIds = $assignedRoleIds;
        $visitedRoleIds = [];

        while (! empty($currentRoleIds)) {
            $roles =
                Role::query()
                    ->whereIn(
                        'id',
                        $currentRoleIds
                    )
                    ->get([
                        'id',
                        'parent_id',
                    ]);

            $nextParentRoleIds = [];

            foreach ($roles as $role) {
                $roleId =
                    (int) $role->id;

                if (
                    in_array(
                        $roleId,
                        $visitedRoleIds,
                        true
                    )
                ) {
                    continue;
                }

                $visitedRoleIds[] =
                    $roleId;

                if (
                    $role->parent_id !== null
                ) {
                    $parentRoleId =
                        (int) $role->parent_id;

                    if (
                        ! in_array(
                            $parentRoleId,
                            $ancestorRoleIds,
                            true
                        )
                    ) {
                        $ancestorRoleIds[] =
                            $parentRoleId;
                    }

                    if (
                        ! in_array(
                            $parentRoleId,
                            $visitedRoleIds,
                            true
                        )
                    ) {
                        $nextParentRoleIds[] =
                            $parentRoleId;
                    }
                }
            }

            $currentRoleIds =
                array_values(
                    array_unique(
                        $nextParentRoleIds
                    )
                );
        }

        $hierarchyUserIds = [];

        if (! empty($ancestorRoleIds)) {
            $hierarchyUserIds =
                User::query()
                    ->where(
                        'organization_id',
                        $organizationId
                    )
                    ->whereHas(
                        'roles',
                        function ($query) use ($ancestorRoleIds) {
                            $query->whereIn(
                                'roles.id',
                                $ancestorRoleIds
                            );
                        }
                    )
                    ->pluck('id')
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->toArray();
        }

        $superAdminUserIds =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->whereHas(
                    'roles',
                    function ($query) {
                        $query->where(
                            'roles.name',
                            'super-admin'
                        );
                    }
                )
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->toArray();

        $recipientIds =
            array_merge(
                $hierarchyUserIds,
                $superAdminUserIds
            );

        if ($includeTargetUser) {
            $recipientIds[] =
                (int) $targetUser->id;
        }

        return collect($recipientIds)
            ->filter()
            ->map(
                fn ($id) =>
                    (int) $id
            )
            ->unique()
            ->values()
            ->toArray();
    }

}