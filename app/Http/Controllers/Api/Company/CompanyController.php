<?php

namespace App\Http\Controllers\Api\Company;

use App\Http\Controllers\Controller;
use App\Models\Company\AtsCompany;
use App\Models\Company\AtsCompanyHrComment;
use App\Services\UserAvatarService;
use App\Models\Company\AtsCompanyHrLocation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;

class CompanyController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | All Companies Listing
    |--------------------------------------------------------------------------
    |
    | Supports:
    | search        => company name/code/legal name/industry/HR name/email/
    |                  designation/location/owner name/email
    | status        => active|inactive|on_hold
    | location      => city/state
    | industry      => exact industry filter
    | sort_by       => recently_updated|new_to_old|old_to_new|a_to_z|z_to_a
    | page/per_page => pagination
    |
    | Master searches:
    | location_search
    | industry_search
    |
    */
    
    

    public function companyMaster(Request $request)
{
    try {
        $search = trim(
            (string) $request->get('search', '')
        );

        $companies = AtsCompany::query()
            ->select([
                'id',
                'company_name',
            ])
            ->when(
                $search !== '',
                function ($query) use ($search) {
                    $query->where(
                        'company_name',
                        'like',
                        '%' . $search . '%'
                    );
                }
            )
            ->orderBy('company_name', 'asc')
            ->get()
            ->map(function ($company) {
                return [
                    'id' => $company->id,
                    'name' => $company->company_name,
                ];
            })
            ->values();

        return response()->json(
            data_res(
                200,
                'Companies fetched successfully.',
                $companies
            ),
            200
        );

    } catch (\Throwable $e) {
        Log::error(
            'Company master error: ' . $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                'Oops! Something went wrong. Please try again later.',
                [
                    'error' => $e->getMessage(),
                ]
            ),
            500
        );
    }
}
public function internalOwnersMaster(Request $request)
{
    try {
        $search = trim((string) $request->get('search', ''));
       $users = User::query()
    ->select(['id', 'first_name', 'last_name', 'avatar'])
    ->when($search !== '', function ($query) use ($search) {
        $query->where(function ($q) use ($search) {
            $q->where('first_name', 'like', '%' . $search . '%')
                ->orWhere('last_name', 'like', '%' . $search . '%')
                ->orWhereRaw(
                    "CONCAT(first_name, ' ', last_name) LIKE ?",
                    ['%' . $search . '%']
                );

            if (preg_match('/^[0-9]{10}$/D', $search) === 1) {
                $q->orWhere('mobile_number', '=', $search);
            }
        });
    })
    ->orderByRaw('CASE WHEN id = 1 THEN 0 ELSE 1 END')
    ->orderBy('first_name')
    ->orderBy('last_name')
    ->get()
    ->map(fn ($user) => [
        'id' => $user->id,
        'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
        'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),
        'is_default' => (int) $user->id === 1,
    ])
    ->values();
        return response()->json(data_res(200, 'Internal owners fetched successfully.', $users), 200);
    } catch (\Throwable $e) {
        Log::error('Internal owners master error: '.$e->getMessage());
        return response()->json(data_res(500, 'Oops! Something went wrong. Please try again later.', ['error'=>$e->getMessage()]), 500);
    }
}

public function changeStatus(
    Request $request,
    $companyId
) {
    $validator = Validator::make(
        $request->all(),
        [
            'status' => [
                'required',
                Rule::in([
                    'active',
                    'inactive',
                    'on_hold',
                ]),
            ],
        ]
    );

 if ($validator->fails()) {
    return response()->json(
        data_res(
            422,
            $validator->errors()->first(),
            $validator->errors()
        ),
        422
    );
}

    DB::beginTransaction();

    try {
        $company = AtsCompany::query()
            ->where(
                'id',
                $companyId
            )
            ->lockForUpdate()
            ->first();

        if (! $company) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'Company not found.',
                    null
                ),
                404
            );
        }

        $auditOldStatus = $company->status;

      if ($company->status === $request->status) {
    DB::rollBack();

    return response()->json(
        data_res(
            422,
            'Company is already ' .
            str_replace(
                '_',
                ' ',
                $request->status
            ) .
            '.',
            null
        ),
        422
    );
}

        $company->status =
            $request->status;

        $company->updated_by =
            $request->user()?->id
            ?? auth()->id();

        $company->save();

        AuditLogService::log(
            module: 'companies',
            entityType: 'company',
            entityId: $company->id,
            action: 'status_updated',
            actor: $request->user(),
            data: [
                'company' => [
                    'id' => $company->id,
                    'company_code' => $company->company_code,
                    'company_name' => $company->company_name,
                    'created_by' => $company->created_by,
                    'edited_on_behalf_of' =>
                        $request->user()
                        &&
                        ! empty($company->created_by)
                        &&
                        (int) $request->user()->id !==
                        (int) $company->created_by,
                ],
                'changed_fields' => [
                    'status' => [
                        'old' => $auditOldStatus,
                        'new' => $company->status,
                    ],
                ],
            ],
            organizationId: $request->user()?->organization_id ?? 1
        );

        DB::commit();

        $companyNotificationUserIds =
            $this->companyNotificationUserIds(
                (int) $company->id,
                $request->user()?->id
            );

        if (! empty($companyNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $companyNotificationUserIds,

                module:
                    'companies',

                process:
                    'company_status',

                type:
                    'company_status_updated',

                title:
                    'Company Status Updated',

                message:
                    'Company "' .
                    $company->company_name .
                    '" status has been updated to ' .
                    str_replace(
                        '_',
                        ' ',
                        $company->status
                    ) .
                    '.',

                entityType:
                    'company',

                entityId:
                    (int) $company->id,

                data: [
                    'company_id' =>
                        (int) $company->id,

                    'company_name' =>
                        $company->company_name,

                    'old_status' =>
                        $auditOldStatus,

                    'new_status' =>
                        $company->status,
                ],

                redirectData: [
                    'module' =>
                        'companies',

                    'screen' =>
                        'company_preview',

                    'company_id' =>
                        (int) $company->id,
                ],

                organizationId:
                    $request->user()?->organization_id
                    ?? 1,

                createdBy:
                    $request->user()?->id
            );
        }

        return response()->json(
            data_res(
                200,
                'Company status updated successfully.',
                [
                    'id' =>
                        $company->id,

                    'company_name' =>
                        $company->company_name,

                    'status' =>
                        $company->status,

                    'updated_at' =>
                        $company->updated_at,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'Company status update error: ' .
            $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                'Oops! Something went wrong. Please try again later.',
                [
                    'error' =>
                        $e->getMessage(),
                ]
            ),
            500
        );
    }
}
    public function index(Request $request)
    {
        try {
            $validator = Validator::make(
                $request->all(),
                [
                    'search' =>
                        'nullable|string|max:255',

                    'status' =>
                        'nullable|in:active,inactive,on_hold',

                    'location' =>
                        'nullable|string|max:255',

                    'industry' =>
                        'nullable|string|max:255',

                    'sort_by' =>
                        'nullable|in:recently_updated,new_to_old,old_to_new,a_to_z,z_to_a',

                    'location_search' =>
                        'nullable|string|max:255',

                    'industry_search' =>
                        'nullable|string|max:255',

                    'page' =>
                        'nullable|integer|min:1',

                    'per_page' =>
                        'nullable|integer|min:1|max:100',
                ]
            );

          if ($validator->fails()) {
    return response()->json(
        data_res(
            422,
            $validator->errors()->first(),
            $validator->errors()
        ),
        422
    );
}

            $query = AtsCompany::query()
        ->with([
           'internalOwners:id,first_name,last_name,email,mobile_number,status,avatar',

            'hrContacts.mobiles',

            'hrContacts.locations',

          'hrContacts.internalRecruiters:id,first_name,last_name,email,mobile_number,status,avatar',

            'hrContacts.comments.commenter:id,first_name,last_name,email,avatar',

            'primaryHr.locations',

            'primaryHr.internalRecruiters:id,first_name,last_name,email,mobile_number,status,avatar',
        ])
        ->withCount('hrContacts');

            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */
            if ($request->filled('search')) {
                $search =
                    trim(
                        $request->search
                    );

                $query->where(
                    function ($q) use ($search) {
                        $q->where(
                            'company_name',
                            'like',
                            "%{$search}%"
                        )
                            ->orWhere(
                                'company_code',
                                'like',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'legal_name',
                                'like',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'industry',
                                'like',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'website',
                                'like',
                                "%{$search}%"
                            )
                            ->orWhere(
                                'address',
                                'like',
                                "%{$search}%"
                            )
                            ->orWhereHas(
                                'internalOwners',
                                function ($ownerQuery) use ($search) {
                                    $ownerQuery
                                        ->where('first_name', 'like', "%{$search}%")
                                        ->orWhere('last_name', 'like', "%{$search}%")
                                        ->orWhere('email', 'like', "%{$search}%")
                                       ->when(
    preg_match('/^[0-9]{10}$/D', $search) === 1,
    fn ($q) => $q->orWhere('mobile_number', '=', $search)
)
                                        ->orWhereRaw(
                                            "CONCAT(first_name, ' ', last_name) LIKE ?",
                                            ["%{$search}%"]
                                        );
                                }
                            )
                            ->orWhereHas(
                                'hrContacts',
                                function ($hrQuery) use ($search) {
                                    $hrQuery
                                        ->where(
                                            'full_name',
                                            'like',
                                            "%{$search}%"
                                        )
                                        ->orWhere(
                                            'work_email',
                                            'like',
                                            "%{$search}%"
                                        )
                                        ->orWhere(
                                            'designation',
                                            'like',
                                            "%{$search}%"
                                        )
                                       ->when(
    preg_match('/^[0-9]{10}$/D', $search) === 1,
    fn ($q) => $q->orWhereHas(
        'mobiles',
        function ($mobileQuery) use ($search) {
            $mobileQuery->where(
                'mobile_number',
                '=',
                $search
            );
        }
    )
)
                                        ->orWhereHas(
                                            'locations',
                                            function ($locationQuery) use ($search) {
                                                $locationQuery
                                                    ->where(
                                                        'city',
                                                        'like',
                                                        "%{$search}%"
                                                    )
                                                    ->orWhere(
                                                        'state',
                                                        'like',
                                                        "%{$search}%"
                                                    );
                                            }
                                        );
                                }
                            );
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Status Filter
            |--------------------------------------------------------------------------
            */
            if ($request->filled('status')) {
                $query->where(
                    'status',
                    $request->status
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Industry Filter
            |--------------------------------------------------------------------------
            */
            if ($request->filled('industry')) {
                $query->where(
                    'industry',
                    $request->industry
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Location Filter
            |--------------------------------------------------------------------------
            */
            if ($request->filled('location')) {
                $location =
                    trim(
                        $request->location
                    );

                $query->whereHas(
                    'hrContacts.locations',
                    function ($locationQuery) use ($location) {
                        $locationQuery
                            ->where(
                                'city',
                                'like',
                                "%{$location}%"
                            )
                            ->orWhere(
                                'state',
                                'like',
                                "%{$location}%"
                            );
                    }
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Sorting
            |--------------------------------------------------------------------------
            */
            switch (
                $request->get(
                    'sort_by',
                    'recently_updated'
                )
            ) {
                case 'a_to_z':
                    $query->orderBy(
                        'company_name',
                        'asc'
                    );
                    break;

                case 'z_to_a':
                    $query->orderBy(
                        'company_name',
                        'desc'
                    );
                    break;

                case 'new_to_old':
                    $query->orderBy(
                        'created_at',
                        'desc'
                    );
                    break;

                case 'old_to_new':
                    $query->orderBy(
                        'created_at',
                        'asc'
                    );
                    break;

                case 'recently_updated':
                default:
                    $query->orderBy(
                        'updated_at',
                        'desc'
                    );
                    break;
            }

            $perPage =
                max(
                    1,
                    min(
                        100,
                        (int)
                        $request->get(
                            'per_page',
                            10
                        )
                    )
                );

            $companies =
                $query->paginate(
                    $perPage
                );

            $companies
                ->getCollection()
                ->transform(
                    fn ($company) =>
                        $this->formatCompanyForListing(
                            $company
                        )
                );

            /*
            |--------------------------------------------------------------------------
            | Summary
            |--------------------------------------------------------------------------
            */
            $summary = [
                'total_companies' =>
                    AtsCompany::query()
                        ->count(),

                'active_companies' =>
                    AtsCompany::query()
                        ->where(
                            'status',
                            'active'
                        )
                        ->count(),

                'hr_contacts' =>
                    DB::table(
                        'ats_company_hr_contacts'
                    )->count(),

                'locations' =>
                    DB::table(
                        'ats_company_hr_locations'
                    )
                        ->select(
                            'city',
                            'state'
                        )
                        ->distinct()
                        ->count(),
            ];

            /*
            |--------------------------------------------------------------------------
            | Master Data
            |--------------------------------------------------------------------------
            */
            $locationsMaster =
                AtsCompanyHrLocation::query()
                    ->select(
                        'city',
                        'state'
                    )
                    ->distinct();

            if ($request->filled('location_search')) {
                $locationSearch =
                    trim(
                        $request->location_search
                    );

                $locationsMaster->where(
                    function ($q) use ($locationSearch) {
                        $q->where(
                            'city',
                            'like',
                            "%{$locationSearch}%"
                        )
                            ->orWhere(
                                'state',
                                'like',
                                "%{$locationSearch}%"
                            );
                    }
                );
            }

            $industriesMaster =
                AtsCompany::query()
                    ->whereNotNull(
                        'industry'
                    )
                    ->where(
                        'industry',
                        '!=',
                        ''
                    )
                    ->select(
                        'industry'
                    )
                    ->distinct();

            if ($request->filled('industry_search')) {
                $industriesMaster->where(
                    'industry',
                    'like',
                    '%' .
                    trim(
                        $request->industry_search
                    ) .
                    '%'
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Companies fetched successfully.',
                    [
                        'summary' =>
                            $summary,

                        'master_data' => [
                            'status' => [
                                'active',
                                'inactive',
                                'on_hold',
                            ],

                            'locations' =>
                                $locationsMaster
                                    ->orderBy('city')
                                    ->orderBy('state')
                                    ->get()
                                    ->map(
                                        fn ($location) => [
                                            'city' =>
                                                $location->city,

                                            'state' =>
                                                $location->state,

                                            'label' =>
                                                $location->city .
                                                ', ' .
                                                $location->state,
                                        ]
                                    )
                                    ->values(),

                            'industries' =>
                                $industriesMaster
                                    ->orderBy(
                                        'industry'
                                    )
                                    ->pluck(
                                        'industry'
                                    )
                                    ->values(),

                            'sort_options' => [
                                [
                                    'value' =>
                                        'recently_updated',

                                    'label' =>
                                        'Recently updated',
                                ],
                                [
                                    'value' =>
                                        'new_to_old',

                                    'label' =>
                                        'Newest to Oldest',
                                ],
                                [
                                    'value' =>
                                        'old_to_new',

                                    'label' =>
                                        'Oldest to Newest',
                                ],
                                [
                                    'value' =>
                                        'a_to_z',

                                    'label' =>
                                        'A to Z',
                                ],
                                [
                                    'value' =>
                                        'z_to_a',

                                    'label' =>
                                        'Z to A',
                                ],
                            ],
                        ],

                        'companies' =>
                            $companies->items(),

                        'pagination' => [
                            'current_page' =>
                                $companies
                                    ->currentPage(),

                            'per_page' =>
                                $companies
                                    ->perPage(),

                            'total' =>
                                $companies
                                    ->total(),

                            'last_page' =>
                                $companies
                                    ->lastPage(),

                            'from' =>
                                $companies
                                    ->firstItem(),

                            'to' =>
                                $companies
                                    ->lastItem(),

                            'next_page_url' =>
                                $companies
                                    ->nextPageUrl(),

                            'prev_page_url' =>
                                $companies
                                    ->previousPageUrl(),
                        ],
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {
            Log::error(
                'Company listing error: ' .
                $e->getMessage(),
                [
                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' =>
                            $e->getMessage(),

                        'line' =>
                            $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Create / Update Company
    |--------------------------------------------------------------------------
    |
    | Company + company owners are saved in one request.
    | Owner controller is not required.
    |
    */
    public function save(Request $request)
    {
        $this->normalizeJsonArray(
            $request,
            'internal_owner_ids'
        );

        $this->normalizeBoolean(
            $request,
            'remove_company_logo'
        );

        $validator =
            Validator::make(
                $request->all(),
                [
                    'company_id' =>
                        'nullable|integer|exists:ats_companies,id',

                    'company_name' => [
                        'required',
                        'string',
                        'max:255',

                        Rule::unique(
                            'ats_companies',
                            'company_name'
                        )->ignore(
                            $request->company_id
                        ),
                    ],

                    'legal_name' =>
                        'nullable|string|max:255',

                    'industry' =>
                        'required|string|max:255',

                    'website' =>
                        'nullable|url|max:500',

                    'address' =>
                        'nullable|string|max:2000',

                    'status' =>
                        'required|in:active,inactive,on_hold',
                        'candidate_ownership_days' =>
    'nullable|integer|min:1|max:4294967295',

'task_edit_days' =>
    'nullable|integer|min:1|max:4294967295',
                    'company_logo' =>
                        'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',

                    'remove_company_logo' =>
                        'nullable|boolean',

                    'internal_owner_ids' => 'nullable|array',
                    'internal_owner_ids.*' => 'integer|distinct|exists:users,id',
                ]
            );

      if ($validator->fails()) {
    return response()->json(
        data_res(
            422,
            'Invalid data provided.',
            $validator->errors()
        ),
        422
    );
}

        DB::beginTransaction();

        try {
            $company =
                $request->filled('company_id')
                    ? AtsCompany::query()
                        ->where(
                            'id',
                            $request->company_id
                        )
                        ->lockForUpdate()
                        ->first()
                    : new AtsCompany();

            if (! $company) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Company not found.',
                        null
                    ),
                    404
                );
            }

            $isNew =
                ! $company->exists;

            $auditBeforeUpdate =
                $isNew
                    ? null
                    : $this->buildCompanyAuditSnapshot(
                        $company->id
                    );

            if ($isNew) {
                $company->created_by =
                    $request->user()?->id
                    ?? auth()->id();
            } else {
                $company->updated_by =
                    $request->user()?->id
                    ?? auth()->id();
            }

            $company->company_name =
                trim(
                    $request->company_name
                );

            $company->legal_name =
                $request->filled('legal_name')
                    ? trim(
                        $request->legal_name
                    )
                    : null;

            $company->industry =
                trim(
                    $request->industry
                );

            $company->website =
                $request->website;

            $company->address =
                $request->address;

            $company->status =
                $request->status;
                if ($request->has('candidate_ownership_days')) {
    $company->candidate_ownership_days =
        $request->input('candidate_ownership_days');
} elseif ($isNew) {
    $company->candidate_ownership_days = 7;
}

if ($request->has('task_edit_days')) {
    $company->task_edit_days =
        $request->input('task_edit_days');
} elseif ($isNew) {
    $company->task_edit_days = 7;
}
// Validate task edit days against candidate ownership days
$ownershipDays = (int) ($company->candidate_ownership_days ?? 7);
$editDays = (int) ($company->task_edit_days ?? 7);

if ($editDays < $ownershipDays) {
    $validator->errors()->add(
        'task_edit_days',
        'Task edit days cannot be less than candidate ownership days.'
    );

    DB::rollBack();

    return response()->json(
        data_res(
            422,
            'Invalid data provided.',
            $validator->errors()
        ),
        422
    );
}

            /*
            |--------------------------------------------------------------------------
            | Remove Company Logo
            |--------------------------------------------------------------------------
            */
            if (
                $request->boolean(
                    'remove_company_logo'
                )
                &&
                $company->company_logo_path
            ) {
                if (
                    Storage::disk('public')
                        ->exists(
                            $company->company_logo_path
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $company->company_logo_path
                        );
                }

                $company->company_logo_path =
                    null;
            }

            /*
            |--------------------------------------------------------------------------
            | Upload / Replace Logo
            |--------------------------------------------------------------------------
            */
            if ($request->hasFile('company_logo')) {
                if (
                    $company->company_logo_path
                    &&
                    Storage::disk('public')
                        ->exists(
                            $company->company_logo_path
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $company->company_logo_path
                        );
                }

                $company->company_logo_path =
                    $request
                        ->file('company_logo')
                        ->store(
                            'companies/logos',
                            'public'
                        );
            }

            $company->save();

            /*
            |--------------------------------------------------------------------------
            | Generate Company Code
            |--------------------------------------------------------------------------
            */
            if (! $company->company_code) {
                $company->company_code =
                    'COMP-' .
                    str_pad(
                        $company->id,
                        4,
                        '0',
                        STR_PAD_LEFT
                    );

                $company->save();
            }

            // Internal owners: Super Admin (user ID 1) is always mapped.
            if ($isNew || $request->has('internal_owner_ids')) {
                $internalOwnerIds = collect($request->input('internal_owner_ids', []))->map(fn ($id) => (int) $id)->filter()->push(1)->unique()->values()->all();
                $company->internalOwners()->sync($internalOwnerIds);
            } else {
                $company->internalOwners()->syncWithoutDetaching([1]);
            }

            $auditAfterSave =
                $this->buildCompanyAuditSnapshot(
                    $company->id
                );

            if ($isNew) {
                AuditLogService::log(
                    module: 'companies',
                    entityType: 'company',
                    entityId: $company->id,
                    action: 'created',
                    actor: $request->user(),
                    data: [
                        'company' => [
                            'id' => $company->id,
                            'company_code' => $company->company_code,
                            'company_name' => $company->company_name,
                            'created_by' => $company->created_by,
                        ],
                        'snapshot' => $auditAfterSave,
                    ],
                    organizationId: $request->user()?->organization_id ?? 1
                );
            } else {
                $auditChangedFields =
                    $this->buildCompanyAuditChangedFields(
                        $auditBeforeUpdate ?? [],
                        $auditAfterSave ?? []
                    );

                if (! empty($auditChangedFields)) {
                    AuditLogService::log(
                        module: 'companies',
                        entityType: 'company',
                        entityId: $company->id,
                        action: 'updated',
                        actor: $request->user(),
                        data: [
                            'company' => [
                                'id' => $company->id,
                                'company_code' => $company->company_code,
                                'company_name' => $company->company_name,
                                'created_by' => $company->created_by,
                                'edited_on_behalf_of' =>
                                    $request->user()
                                    &&
                                    ! empty($company->created_by)
                                    &&
                                    (int) $request->user()->id !==
                                    (int) $company->created_by,
                            ],
                            'changed_fields' => $auditChangedFields,
                        ],
                        organizationId: $request->user()?->organization_id ?? 1
                    );
                }
            }

            DB::commit();

            if (
                $isNew
                ||
                ! empty(
                    $auditChangedFields
                    ?? []
                )
            ) {
                $companyNotificationUserIds =
                    $this->companyNotificationUserIds(
                        (int) $company->id,
                        $request->user()?->id
                    );

                if (! empty($companyNotificationUserIds)) {
                    AtsNotificationService::sendToUsers(
                        userIds:
                            $companyNotificationUserIds,

                        module:
                            'companies',

                        process:
                            $isNew
                                ? 'company_created'
                                : 'company_updated',

                        type:
                            $isNew
                                ? 'company_created'
                                : 'company_updated',

                        title:
                            $isNew
                                ? 'Company Created'
                                : 'Company Updated',

                        message:
                            $isNew
                                ? 'Company "' .
                                    $company->company_name .
                                    '" has been created.'
                                : 'Company "' .
                                    $company->company_name .
                                    '" has been updated.',

                        entityType:
                            'company',

                        entityId:
                            (int) $company->id,

                        data: [
                            'company_id' =>
                                (int) $company->id,

                            'company_code' =>
                                $company->company_code,

                            'company_name' =>
                                $company->company_name,

                            'status' =>
                                $company->status,

                            'changed_fields' =>
                                $isNew
                                    ? null
                                    : (
                                        $auditChangedFields
                                        ?? []
                                    ),
                        ],

                        redirectData: [
                            'module' =>
                                'companies',

                            'screen' =>
                                'company_preview',

                            'company_id' =>
                                (int) $company->id,
                        ],

                        organizationId:
                            $request->user()?->organization_id
                            ?? 1,

                        createdBy:
                            $request->user()?->id
                    );
                }
            }

            return response()->json(
                data_res(
                    200,
                    $isNew
                        ? 'Company created successfully.'
                        : 'Company updated successfully.',
                    $this->formatCompany(
                        $company->id
                    )
                ),
                200
            );

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(
                'Company save error: ' .
                $e->getMessage(),
                [
                    'line' =>
                        $e->getLine(),

                    'file' =>
                        $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' =>
                            $e->getMessage(),

                        'line' =>
                            $e->getLine(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Single Company
    |--------------------------------------------------------------------------
    */
    public function show($id)
    {
        
        $company =
            AtsCompany::query()
                ->where(
                    'id',
                    $id
                )
                ->first();

        if (! $company) {
            return response()->json(
                data_res(
                    404,
                    'Company not found.',
                    null
                ),
                404
            );
        }

        $companyData =
            $this->formatCompany(
                $company->id
            );

        $currentUser =
            request()->user();

        $companyData['audit_log'] =
            $currentUser
            &&
            $currentUser->hasRole('super-admin')
                ? AuditLogService::getEntityLog(
                    organizationId:
                        $currentUser->organization_id
                        ?? 1,

                    module:
                        'companies',

                    entityType:
                        'company',

                    entityId:
                        $company->id
                )
                : null;

        return response()->json(
            data_res(
                200,
                'Company fetched successfully.',
                $companyData
            ),
            200
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Company
    |--------------------------------------------------------------------------
    */
    public function destroy($id)
    {
        DB::beginTransaction();

        try {
            $company =
                AtsCompany::with(
                    'hrContacts'
                )
                    ->where(
                        'id',
                        $id
                    )
                    ->lockForUpdate()
                    ->first();

            if (! $company) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'Company not found.',
                        null
                    ),
                    404
                );
            }

            $auditDeletedCompany =
                $this->buildCompanyAuditSnapshot(
                    $company->id
                );

            if (
                $company->company_logo_path
                &&
                Storage::disk('public')
                    ->exists(
                        $company->company_logo_path
                    )
            ) {
                Storage::disk('public')
                    ->delete(
                        $company->company_logo_path
                    );
            }

            foreach (
                $company->hrContacts
                as $hr
            ) {
                if (
                    $hr->profile_photo_path
                    &&
                    Storage::disk('public')
                        ->exists(
                            $hr->profile_photo_path
                        )
                ) {
                    Storage::disk('public')
                        ->delete(
                            $hr->profile_photo_path
                        );
                }
            }

            $companyNotificationUserIds =
                $this->companyNotificationUserIds(
                    (int) $company->id,
                    request()->user()?->id
                );

            $companyNotificationName =
                $company->company_name;

            $company->delete();

            $currentUser =
                request()->user();

            AuditLogService::log(
                module: 'companies',
                entityType: 'company',
                entityId: $id,
                action: 'deleted',
                actor: $currentUser,
                data: [
                    'company' => [
                        'id' => (int) $id,
                        'company_code' => data_get(
                            $auditDeletedCompany,
                            'company_code'
                        ),
                        'company_name' => data_get(
                            $auditDeletedCompany,
                            'company_name'
                        ),
                        'created_by' => data_get(
                            $auditDeletedCompany,
                            'created_by'
                        ),
                    ],
                    'snapshot' => $auditDeletedCompany,
                ],
                organizationId: $currentUser?->organization_id ?? 1
            );

            DB::commit();

            if (! empty($companyNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds:
                        $companyNotificationUserIds,

                    module:
                        'companies',

                    process:
                        'company_deleted',

                    type:
                        'company_deleted',

                    title:
                        'Company Deleted',

                    message:
                        'Company "' .
                        $companyNotificationName .
                        '" has been deleted.',

                    entityType:
                        'company',

                    entityId:
                        (int) $id,

                    data: [
                        'company_id' =>
                            (int) $id,

                        'company_name' =>
                            $companyNotificationName,
                    ],

                    redirectData: [
                        'module' =>
                            'companies',

                        'screen' =>
                            'company_list',
                    ],

                    organizationId:
                        $currentUser?->organization_id
                        ?? 1,

                    createdBy:
                        $currentUser?->id
                );
            }

            return response()->json(
                data_res(
                    200,
                    'Company deleted successfully.',
                    null
                ),
                200
            );

        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error(
                'Company delete error: ' .
                $e->getMessage()
            );

            return response()->json(
                data_res(
                    500,
                    'Oops! Something went wrong. Please try again later.',
                    [
                        'error' =>
                            $e->getMessage(),
                    ]
                ),
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Full Company Formatter
    |--------------------------------------------------------------------------
    */
    private function formatCompany(
        int $companyId
    ): ?array {
        $company =
            AtsCompany::with([
               'internalOwners:id,first_name,last_name,email,mobile_number,status,avatar',
                                'hrContacts.mobiles',
                'hrContacts.locations',
               'hrContacts.internalRecruiters:id,first_name,last_name,email,mobile_number,status,avatar',
                'hrContacts.comments.commenter:id,first_name,last_name,email,avatar',
                'primaryHr.locations',
                'creator:id,first_name,last_name,email,mobile_number',
                'updater:id,first_name,last_name,email,mobile_number',
            ])
                ->find(
                    $companyId
                );

        if (! $company) {
            return null;
        }

        return [
            'id' =>
                $company->id,

            'company_code' =>
                $company->company_code,

            'company_name' =>
                $company->company_name,

            'legal_name' =>
                $company->legal_name,

            'industry' =>
                $company->industry,

            'website' =>
                $company->website,

            'address' =>
                $company->address,
                'candidate_ownership_days' =>
    $company->candidate_ownership_days,

'task_edit_days' =>
    $company->task_edit_days,

            'company_logo_url' =>
                $company->company_logo_path
                    ? asset(
                        'storage/' .
                        $company->company_logo_path
                    )
                    : null,

            'status' =>
                $company->status,

            'internal_owners' => $company->internalOwners->map(fn ($user) => $this->formatInternalUser($user))->values(),

            'primary_hr_contact_id' =>
                $company
                    ->primaryHr?->id,

            /*
            |--------------------------------------------------------------------------
            | Company Locations
            |--------------------------------------------------------------------------
            |
            | Unique hiring locations from all HR contacts.
            |
            */
            'locations' =>
                $company
                    ->hrContacts
                    ->flatMap(
                        fn ($hr) =>
                            $hr->locations
                    )
                    ->map(
                        fn ($location) => [
                            'id' =>
                                $location->id,

                            'city' =>
                                $location->city,

                            'state' =>
                                $location->state,

                            'label' =>
                                $location->hiring_scope === 'pan_india'
                                    ? $location->area
                                    : $location->city .
                                        ', ' .
                                        $location->state,
                        ]
                    )
                    ->unique(
                        fn ($location) =>
                            strtolower(
                                trim(
                                    $location['city'] .
                                    '|' .
                                    $location['state']
                                )
                            )
                    )
                    ->values(),

            'primary_location' =>
                $company
                    ->primaryHr
                    ?->locations
                    ?->first()
                    ? [
                        'id' =>
                            $company
                                ->primaryHr
                                ->locations
                                ->first()
                                ->id,

                        'city' =>
                            $company
                                ->primaryHr
                                ->locations
                                ->first()
                                ->city,

                        'state' =>
                            $company
                                ->primaryHr
                                ->locations
                                ->first()
                                ->state,

                        'label' =>
                            $company
                                ->primaryHr
                                ->locations
                                ->first()
                                ->hiring_scope === 'pan_india'
                                ? $company
                                    ->primaryHr
                                    ->locations
                                    ->first()
                                    ->area
                                : $company
                                    ->primaryHr
                                    ->locations
                                    ->first()
                                    ->city
                                    .
                                    ', '
                                    .
                                    $company
                                        ->primaryHr
                                        ->locations
                                        ->first()
                                        ->state,
                    ]
                    : null,

            'hr_contacts_count' =>
                $company
                    ->hrContacts
                    ->count(),

            'hr_contacts' =>
                $company
                    ->hrContacts
                    ->map(
                        fn ($hr) =>
                            $this->formatHrForCompany(
                                $hr
                            )
                    )
                    ->values(),

            'created_by' =>
                $company->creator
                    ? [
                        'id' =>
                            $company
                                ->creator
                                ->id,

                        'full_name' =>
                            trim(
                                ($company
                                    ->creator
                                    ->first_name
                                    ?? '')
                                .
                                ' '
                                .
                                ($company
                                    ->creator
                                    ->last_name
                                    ?? '')
                            ),

                        'email' =>
                            $company
                                ->creator
                                ->email,
                    ]
                    : null,

            'updated_by' =>
                $company->updater
                    ? [
                        'id' =>
                            $company
                                ->updater
                                ->id,

                        'full_name' =>
                            trim(
                                ($company
                                    ->updater
                                    ->first_name
                                    ?? '')
                                .
                                ' '
                                .
                                ($company
                                    ->updater
                                    ->last_name
                                    ?? '')
                            ),

                        'email' =>
                            $company
                                ->updater
                                ->email,
                    ]
                    : null,

            'created_at' =>
                $company->created_at,

            'updated_at' =>
                $company->updated_at,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Listing Formatter
    |--------------------------------------------------------------------------
    */
    private function formatCompanyForListing(
        AtsCompany $company
    ): array {
        $locations =
            $company
                ->hrContacts
                ->flatMap(
                    fn ($hr) =>
                        $hr->locations
                )
                ->map(
                    fn ($location) =>
                        $location->hiring_scope === 'pan_india'
                            ? $location->area
                            : $location->city .
                                ', ' .
                                $location->state
                )
                ->filter()
                ->unique()
                ->values();

        $primaryLocation =
            $company
                ->primaryHr?->locations
                ?->first();

        return [
            'id' =>
                $company->id,

            'company_code' =>
                $company->company_code,

            'company_name' =>
                $company->company_name,

            'legal_name' =>
                $company->legal_name,

            'industry' =>
                $company->industry,

                'candidate_ownership_days' =>
    $company->candidate_ownership_days,

'task_edit_days' =>
    $company->task_edit_days,

            'status' =>
                $company->status,

            'company_logo_url' =>
                $company->company_logo_path
                    ? asset(
                        'storage/' .
                        $company
                            ->company_logo_path
                    )
                    : null,

            'headquarters' =>
                $primaryLocation
                    ? (
                        $primaryLocation->hiring_scope === 'pan_india'
                            ? $primaryLocation->area
                            : $primaryLocation->city .
                                ', ' .
                                $primaryLocation->state
                    )
                    : $company->address,

            'website' =>
                $company->website,

            'internal_owners' => $company->internalOwners->map(fn ($user) => $this->formatInternalUser($user))->values(),

            'hr_contacts_count' =>
                (int)
                $company
                    ->hr_contacts_count,

            'locations' =>
                $locations,

            'location_details' =>
                $company
                    ->hrContacts
                    ->flatMap(
                        fn ($hr) =>
                            $hr->locations
                    )
                    ->map(
                        fn ($location) => [
                            'id' =>
                                $location->id,

                            'city' =>
                                $location->city,

                            'state' =>
                                $location->state,

                            'label' =>
                                $location->hiring_scope === 'pan_india'
                                    ? $location->area
                                    : $location->city .
                                        ', ' .
                                        $location->state,
                        ]
                    )
                    ->unique(
                        fn ($location) =>
                            strtolower(
                                trim(
                                    $location['city'] .
                                    '|' .
                                    $location['state']
                                )
                            )
                    )
                    ->values(),

            'primary_location' =>
                $primaryLocation
                    ? [
                        'id' =>
                            $primaryLocation->id,

                        'city' =>
                            $primaryLocation->city,

                        'state' =>
                            $primaryLocation->state,

                        'label' =>
                            $primaryLocation->hiring_scope === 'pan_india'
                                ? $primaryLocation->area
                                : $primaryLocation->city .
                                    ', ' .
                                    $primaryLocation->state,
                    ]
                    : null,

            'primary_hr_contact_id' =>
                $company
                    ->primaryHr?->id,

            'hr_contacts' =>
                $company
                    ->hrContacts
                    ->map(
                        fn ($hr) =>
                            $this->formatHrForCompany(
                                $hr
                            )
                    )
                    ->values(),

            'updated_at' =>
                $company->updated_at,

            'created_at' =>
                $company->created_at,
        ];
    }

private function formatInternalUser($user): array
{
    return [
        'id' => $user->id,
        'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
        'email' => $user->email,
        'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),
        'mobile_number' => $user->mobile_number,
        'status' => $user->status,
        'is_super_admin_default' => (int) $user->id === 1,
    ];
}

 private function formatHrForCompany(
    $hr
): array {
    return [
        'id' =>
            $hr->id,

        'full_name' =>
            $hr->full_name,

        'work_email' =>
            $hr->work_email,

        'designation' =>
            $hr->designation,

        'status' =>
            $hr->status,

        'is_primary' =>
            (bool) $hr->is_primary,

        'profile_photo_url' =>
            $hr->profile_photo_path
                ? asset(
                    'storage/' .
                    $hr->profile_photo_path
                )
                : null,

        'mobile_numbers' =>
            $hr
                ->mobiles
                ->map(
                    fn ($mobile) => [
                        'id' =>
                            $mobile->id,

                        'country_code' =>
                            $mobile->country_code,

                        'mobile_number' =>
                            $mobile->mobile_number,

                        'is_primary' =>
                            (bool)
                            $mobile->is_primary,
                    ]
                )
                ->values(),

        'hiring_locations' =>
            $hr
                ->locations
                ->map(
                    fn ($location) => [
                        'id' =>
                            $location->id,

                        'city' =>
                            $location->city,

                        'state' =>
                            $location->state,

                        'label' =>
                            $location->hiring_scope === 'pan_india'
                                ? $location->area
                                : $location->city .
                                    ', ' .
                                    $location->state,
                    ]
                )
                ->values(),

        'internal_recruiters' =>
            $hr
                ->internalRecruiters
                ->map(
                    fn ($user) => [
                        'id' =>
                            $user->id,

                        'name' =>
                            trim(
                                ($user->first_name ?? '') .
                                ' ' .
                                ($user->last_name ?? '')
                            ),

                        'email' =>
                            $user->email,
                            'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),

                        'mobile_number' =>
                            $user->mobile_number,

                        'status' =>
                            $user->status,
                    ]
                )
                ->values(),

        /*
        |--------------------------------------------------------------------------
        | HR Comments
        |--------------------------------------------------------------------------
        */

        'comments_count' =>
            $hr->comments->count(),

        'comments' =>
            $hr
                ->comments
                ->take(10)
                ->map(
                    fn ($comment) =>
                        $this->formatHrComment(
                            $comment
                        )
                )
                ->values(),

        'has_more_comments' =>
            $hr->comments->count() > 10,

        'communication_preferences' => [
            'hiring_updates' =>
                (bool)
                $hr->hiring_updates,

            'interview_coordination' =>
                (bool)
                $hr->interview_coordination,

            'offer_communication' =>
                (bool)
                $hr->offer_communication,
        ],

        /*
         * Keeping your old comment field untouched.
         */
        'comment' =>
            $hr->comment,
    ];
}

    private function formatHrComment(
        AtsCompanyHrComment $comment
    ): array {
        $user = $comment->commenter;

        return [
            'id' => $comment->id,
            'comment' => $comment->comment,
            'commented_by' => $user
                ? [
                    'id' => $user->id,
                    'name' => trim(
                        ($user->first_name ?? '') . ' ' .
                        ($user->last_name ?? '')
                    ),
                    'email' => $user->email,
                   'avatar_url' => app(UserAvatarService::class)->cachedAvatarUrl($user),
                ]
                : null,
            'commented_at' => [
                'datetime' => optional($comment->created_at)->format('Y-m-d H:i:s'),
                'date' => optional($comment->created_at)->format('Y-m-d'),
                'display_date' => optional($comment->created_at)->format('M d, Y'),
                'time' => optional($comment->created_at)->format('h:i A'),
                'display' => optional($comment->created_at)->format('M d, Y \\a\\t h:i A'),
            ],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Company Audit Snapshot
    |--------------------------------------------------------------------------
    */
    private function buildCompanyAuditSnapshot(
        int $companyId
    ): array {
        $company =
            AtsCompany::with([
                'internalOwners:id',
            ])
                ->find(
                    $companyId
                );

        if (! $company) {
            return [];
        }

        return [
            'id' =>
                $company->id,

            'company_code' =>
                $company->company_code,

            'company_name' =>
                $company->company_name,

            'legal_name' =>
                $company->legal_name,

            'industry' =>
                $company->industry,

            'website' =>
                $company->website,

            'address' =>
                $company->address,
                'candidate_ownership_days' =>
    $company->candidate_ownership_days,

'task_edit_days' =>
    $company->task_edit_days,

            'status' =>
                $company->status,

            'company_logo_path' =>
                $company->company_logo_path,

            'created_by' =>
                $company->created_by,

            'internal_owner_ids' =>
                $company
                    ->internalOwners
                    ->pluck('id')
                    ->map(
                        fn ($userId) =>
                            (int) $userId
                    )
                    ->sort()
                    ->values()
                    ->toArray(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Company Audit Changed Fields
    |--------------------------------------------------------------------------
    */
    private function buildCompanyAuditChangedFields(
        array $before,
        array $after
    ): array {
        $changedFields = [];

        $fields = [
            'company_name',
            'legal_name',
            'industry',
            'website',
            'address',
            'candidate_ownership_days',
'task_edit_days',
            'status',
            'company_logo_path',
            'internal_owner_ids',
        ];

        foreach ($fields as $field) {
            $oldValue =
                $before[$field]
                ?? null;

            $newValue =
                $after[$field]
                ?? null;

            if ($oldValue !== $newValue) {
                $changedFields[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        return $changedFields;
    }

    /*
    |--------------------------------------------------------------------------
    | Multipart JSON normalizer
    |--------------------------------------------------------------------------
    */
    private function normalizeJsonArray(
        Request $request,
        string $key
    ): void {
        $value =
            $request->input(
                $key
            );

        if (! is_string($value)) {
            return;
        }

        $decoded =
            json_decode(
                $value,
                true
            );

        if (
            json_last_error() ===
            JSON_ERROR_NONE
            &&
            is_array($decoded)
        ) {
            $request->merge([
                $key =>
                    $decoded,
            ]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Multipart boolean normalizer
    |--------------------------------------------------------------------------
    */
    private function normalizeBoolean(
        Request $request,
        string $key
    ): void {
        if (! $request->has($key)) {
            return;
        }

        $request->merge([
            $key =>
                $this->toBoolean(
                    $request->input(
                        $key
                    )
                ),
        ]);
    }

    private function toBoolean(
        $value
    ): bool {
        if (is_bool($value)) {
            return $value;
        }

        if (
            is_int($value)
            ||
            is_float($value)
        ) {
            return (int) $value === 1;
        }

        return in_array(
            strtolower(
                trim(
                    (string)
                    $value
                )
            ),
            [
                '1',
                'true',
                'yes',
                'on',
            ],
            true
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Company Notification Recipients
    |--------------------------------------------------------------------------
    */

    private function companyNotificationUserIds(
        int $companyId,
        ?int $excludeUserId = null
    ): array {
        $organizationId =
            request()->user()?->organization_id
            ?? 1;

        $internalOwnerIds =
            DB::table(
                'ats_company_internal_owners'
            )
                ->where(
                    'company_id',
                    $companyId
                )
                ->pluck(
                    'user_id'
                );

        $internalRecruiterIds =
            DB::table(
                'ats_company_hr_internal_recruiters'
            )
                ->join(
                    'ats_company_hr_contacts',
                    'ats_company_hr_contacts.id',
                    '=',
                    'ats_company_hr_internal_recruiters.hr_contact_id'
                )
                ->where(
                    'ats_company_hr_contacts.company_id',
                    $companyId
                )
                ->pluck(
                    'ats_company_hr_internal_recruiters.user_id'
                );

        $superAdminIds =
            User::query()
                ->where(
                    'organization_id',
                    $organizationId
                )
                ->role(
                    'super-admin'
                )
                ->pluck(
                    'id'
                );

        return collect()
            ->merge(
                $internalOwnerIds
            )
            ->merge(
                $internalRecruiterIds
            )
            ->merge(
                $superAdminIds
            )
            ->filter()
            ->map(
                fn ($userId) =>
                    (int) $userId
            )
            ->when(
                $excludeUserId !== null,
                fn ($userIds) =>
                    $userIds->reject(
                        fn ($userId) =>
                            (int) $userId ===
                            (int) $excludeUserId
                    )
            )
            ->unique()
            ->values()
            ->all();
    }

}