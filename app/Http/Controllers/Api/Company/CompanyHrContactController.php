<?php

namespace App\Http\Controllers\Api\Company;

use App\Http\Controllers\Controller;
use App\Models\Company\AtsCompany;
use App\Models\Company\AtsCompanyHrComment;
use App\Models\Company\AtsCompanyHrContact;
use App\Models\Company\AtsCompanyHrLocation;
use App\Models\Company\AtsCompanyHrMobile;
use App\Services\UserAvatarService;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;

class CompanyHrContactController extends Controller
{


public function hrMaster(
    Request $request,
    $companyId
) {
    try {
        $company = AtsCompany::query()
            ->select([
                'id',
                'company_name',
            ])
            ->with([
               'internalOwners:id,first_name,last_name,email,mobile_country_code,mobile_number,status,avatar',
            ])
            ->find($companyId);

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

        $search = trim(
            (string) $request->get('search', '')
        );

        $hrId = $request->get('hr_id');

        /*
        |--------------------------------------------------------------------------
        | HR Contacts
        |--------------------------------------------------------------------------
        */

        $hrContacts = AtsCompanyHrContact::query()
            ->where(
                'company_id',
                $companyId
            )
            ->select([
                'id',
                'full_name',
                'is_primary',
            ])
            ->when(
    $search !== '',
    function ($query) use ($search) {
        $query->where(function ($q) use ($search) {
            $q->where(
                'full_name',
                'like',
                '%' . $search . '%'
            );

            if (preg_match('/^[0-9]{10}$/D', $search) === 1) {
                $q->orWhereHas('mobiles', function ($mobile) use ($search) {
                    $mobile->where('mobile_number', '=', $search);
                });
            }
        });
    }
)
            ->orderBy('full_name', 'asc')
            ->get()
            ->map(function ($hr) {
                return [
                    'id' => $hr->id,
                    'name' => $hr->full_name,
                    'is_primary' => (bool) $hr->is_primary,
                ];
            })
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Primary HR
        |--------------------------------------------------------------------------
        */

        $primaryHr = AtsCompanyHrContact::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'is_primary',
                true
            )
            ->select([
                'id',
                'full_name',
                'is_primary',
            ])
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Company Internal Owners / Recruiters
        |--------------------------------------------------------------------------
        */

        $internalOwners = $company
            ->internalOwners
            ->map(function ($user) {
                return [
                    'id' => $user->id,

                    'name' => trim(
                        ($user->first_name ?? '') .
                        ' ' .
                        ($user->last_name ?? '')
                    ),

                    'email' => $user->email,
                    'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),

                    'mobile_number' => trim(
                        ($user->mobile_country_code ?? '') .
                        ' ' .
                        ($user->mobile_number ?? '')
                    ),

                    'status' => $user->status,
                ];
            })
            ->values();

        /*
        |--------------------------------------------------------------------------
        | Selected HR Internal Recruiters
        |--------------------------------------------------------------------------
        */

        $selectedHr = null;

        if ($hrId) {
            $selectedHr = AtsCompanyHrContact::query()
                ->where(
                    'id',
                    $hrId
                )
                ->where(
                    'company_id',
                    $companyId
                )
                ->with([
                    'internalRecruiters:id,first_name,last_name,email,mobile_country_code,mobile_number,status,avatar',
                ])
                ->first();

            if (! $selectedHr) {
                return response()->json(
                    data_res(
                        404,
                        'HR contact not found for this company.',
                        null
                    ),
                    404
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'HR contacts fetched successfully.',
                [
                    'company' => [
                        'id' => $company->id,
                        'name' => $company->company_name,
                    ],

                    /*
                    |--------------------------------------------------------------------------
                    | Company Internal Owners
                    |--------------------------------------------------------------------------
                    */

                    'internal_owners' => $internalOwners,

                    /*
                    |--------------------------------------------------------------------------
                    | Primary HR
                    |--------------------------------------------------------------------------
                    */

                    'primary_hr' => $primaryHr
                        ? [
                            'id' => $primaryHr->id,
                            'name' => $primaryHr->full_name,
                            'is_primary' => (bool) $primaryHr->is_primary,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | All HR Contacts
                    |--------------------------------------------------------------------------
                    */

                    'hr_contacts' => $hrContacts,

                    /*
                    |--------------------------------------------------------------------------
                    | Selected HR
                    |--------------------------------------------------------------------------
                    */

                    'selected_hr' => $selectedHr
                        ? [
                            'id' => $selectedHr->id,

                            'name' =>
                                $selectedHr->full_name,

                            'is_primary' =>
                                (bool) $selectedHr->is_primary,

                            'internal_recruiters' =>
                                $selectedHr
                                    ->internalRecruiters
                                    ->map(function ($user) {
                                        return [
                                            'id' => $user->id,

                                            'name' => trim(
                                                ($user->first_name ?? '') .
                                                ' ' .
                                                ($user->last_name ?? '')
                                            ),

                                            'email' =>
                                                $user->email,
                                                'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),

                                            'mobile_number' => trim(
                                                ($user->mobile_country_code ?? '') .
                                                ' ' .
                                                ($user->mobile_number ?? '')
                                            ),

                                            'status' =>
                                                $user->status,
                                        ];
                                    })
                                    ->values(),
                        ]
                        : null,
                ]
            ),
            200
        );

    } catch (\Throwable $e) {
        Log::error(
            'Company HR master error: ' .
            $e->getMessage()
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


  public function save(
    Request $request,
    $companyId
) {
    $this->normalizeJsonArray(
        $request,
        'mobile_numbers'
    );

    $this->normalizeJsonArray(
        $request,
        'hiring_locations'
    );

    $this->normalizeJsonArray(
        $request,
        'internal_recruiter_ids'
    );

    $this->normalizeJsonArray(
        $request,
        'area'
    );

    $this->normalizeBoolean(
        $request,
        'is_primary'
    );

    $this->normalizeBoolean(
        $request,
        'hiring_updates'
    );

    $this->normalizeBoolean(
        $request,
        'interview_coordination'
    );

    $this->normalizeBoolean(
        $request,
        'offer_communication'
    );

    $this->normalizeBoolean(
        $request,
        'remove_profile_photo'
    );

    /*
    |--------------------------------------------------------------------------
    | Hiring Scope
    |--------------------------------------------------------------------------
    |
    | Store / update follows the same hiring-scope flow as HR import:
    |
    | specific  => hiring_locations is used (city/state)
    | pan_india => area is used and city/state remain NULL
    |
    | Existing payloads that send hiring_scope inside hiring_locations are kept
    | compatible and are not required to change immediately.
    |
    */

    $hiringScope = strtolower(
        trim(
            (string) $request->input(
                'hiring_scope',
                ''
            )
        )
    );

    $requestHiringLocations =
        $request->input(
            'hiring_locations',
            []
        );

    if (
        $hiringScope === ''
        &&
        is_array($requestHiringLocations)
        &&
        ! empty($requestHiringLocations)
    ) {
        $firstLocation =
            $requestHiringLocations[0]
            ?? [];

        $nestedScope = strtolower(
            trim(
                (string) (
                    $firstLocation['hiring_scope']
                    ?? ''
                )
            )
        );

        if (
            in_array(
                $nestedScope,
                [
                    'specific',
                    'pan_india',
                ],
                true
            )
        ) {
            $hiringScope =
                $nestedScope;
        } else {
            $firstCity = trim(
                (string) (
                    $firstLocation['city']
                    ?? ''
                )
            );

            $firstState = trim(
                (string) (
                    $firstLocation['state']
                    ?? ''
                )
            );

            if (
                $firstCity !== ''
                &&
                $firstState !== ''
            ) {
                $hiringScope =
                    'specific';
            }
        }
    }

    if ($hiringScope !== '') {
        $request->merge([
            'hiring_scope' =>
                $hiringScope,
        ]);
    }

    $company =
        AtsCompany::query()
            ->where(
                'id',
                $companyId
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

    $validator =
        Validator::make(
            $request->all(),
            [
                'hr_contact_id' =>
                    'nullable|integer|exists:ats_company_hr_contacts,id',

                'full_name' =>
                    'required|string|max:255',

                'work_email' => [
                    'required',
                    'email',
                    'max:255',

                    Rule::unique(
                        'ats_company_hr_contacts',
                        'work_email'
                    )
                        ->where(
                            fn ($query) =>
                                $query->where(
                                    'company_id',
                                    $companyId
                                )
                        )
                        ->ignore(
                            $request->hr_contact_id
                        ),
                ],

                'designation' =>
                    'required|string|max:255',

                'status' =>
                    'required|in:active,inactive',

                'profile_photo' =>
                    'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',

                'remove_profile_photo' =>
                    'nullable|boolean',

                'mobile_numbers' =>
                    'required|array|min:1',

                'mobile_numbers.*.country_code' =>
                    'required|string|max:10',

                'mobile_numbers.*.mobile_number' =>
                    'required|string|max:30',

                'mobile_numbers.*.is_primary' =>
                    'nullable|boolean',

                'hiring_updates' =>
                    'required|boolean',

                'interview_coordination' =>
                    'required|boolean',

                'offer_communication' =>
                    'required|boolean',

                'comment' =>
                    'nullable|string|max:5000',

                'is_primary' =>
                    'nullable|boolean',

                'hiring_scope' =>
                    'required|in:specific,pan_india',

                'hiring_locations' =>
                    'nullable|array',

                'hiring_locations.*.hiring_scope' =>
                    'nullable|in:specific,pan_india',

                'hiring_locations.*.city' =>
                    'nullable|string|max:255',

                'hiring_locations.*.state' =>
                    'nullable|string|max:255',

                'hiring_locations.*.area' =>
                    'nullable|string|max:255',

                'hiring_locations.*.label' =>
                    'nullable|string|max:255',

                'area' =>
                    'nullable',

                'internal_recruiter_ids' =>
                    'nullable|array',

                'internal_recruiter_ids.*' =>
                    'integer|distinct|exists:users,id',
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

    $normalizedHiringLocations = [];

    /*
    |--------------------------------------------------------------------------
    | Specific Hiring Scope
    |--------------------------------------------------------------------------
    */

    if ($hiringScope === 'specific') {
        $locations =
            $request->input(
                'hiring_locations',
                []
            );

        if (
            ! is_array($locations)
            ||
            empty($locations)
        ) {
            return response()->json(
                data_res(
                    422,
                    'Invalid data provided.',
                    [
                        'hiring_locations' => [
                            'The hiring locations field is required when hiring_scope is specific.',
                        ],
                    ]
                ),
                422
            );
        }

        foreach (
            $locations
            as $index => $location
        ) {
            $city = trim(
                (string) (
                    $location['city']
                    ?? ''
                )
            );

            $state = trim(
                (string) (
                    $location['state']
                    ?? ''
                )
            );

            if (
                $city === ''
                ||
                $state === ''
            ) {
                return response()->json(
                    data_res(
                        422,
                        'Invalid data provided.',
                        [
                            'hiring_locations.' . $index => [
                                'Both city and state are required when hiring_scope is specific.',
                            ],
                        ]
                    ),
                    422
                );
            }

            $normalizedHiringLocations[] = [
                'hiring_scope' =>
                    'specific',

                'city' =>
                    $city,

                'state' =>
                    $state,

                'area' =>
                    null,
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pan India Hiring Scope
    |--------------------------------------------------------------------------
    */

    if ($hiringScope === 'pan_india') {
        $areaInput =
            $request->input(
                'area'
            );

        /*
         * Backward compatibility for an existing payload that may still send
         * area/label inside hiring_locations.
         */
        if (
            ($areaInput === null || $areaInput === '')
            &&
            is_array($requestHiringLocations)
            &&
            ! empty($requestHiringLocations)
        ) {
            $legacyAreas = [];

            foreach (
                $requestHiringLocations
                as $location
            ) {
                $legacyArea =
                    $location['area']
                    ?? $location['label']
                    ?? null;

                if (
                    $legacyArea !== null
                    &&
                    trim((string) $legacyArea) !== ''
                ) {
                    $legacyAreas[] =
                        $legacyArea;
                }
            }

            if (! empty($legacyAreas)) {
                $areaInput =
                    $legacyAreas;
            }
        }

        $areaValues =
            is_array($areaInput)
                ? $areaInput
                : explode(
                    '|',
                    (string) $areaInput
                );

        foreach ($areaValues as $areaValue) {
            $area =
                $this->normalizeHiringArea(
                    $areaValue
                );

            if ($area !== null) {
                $normalizedHiringLocations[] = [
                    'hiring_scope' =>
                        'pan_india',

                    'city' =>
                        null,

                    'state' =>
                        null,

                    'area' =>
                        $area,
                ];
            }
        }

        $normalizedHiringLocations =
            collect(
                $normalizedHiringLocations
            )
                ->unique(
                    fn ($location) =>
                        strtolower(
                            (string) (
                                $location['area']
                                ?? ''
                            )
                        )
                )
                ->values()
                ->all();

        if (empty($normalizedHiringLocations)) {
            return response()->json(
                data_res(
                    422,
                    'Invalid data provided.',
                    [
                        'area' => [
                            'At least one valid area is required when hiring_scope is pan_india.',
                        ],
                    ]
                ),
                422
            );
        }
    }

    DB::beginTransaction();

    try {
        $hr =
            $request->filled('hr_contact_id')
                ? AtsCompanyHrContact::query()
                    ->where(
                        'id',
                        $request->hr_contact_id
                    )
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->lockForUpdate()
                    ->first()
                : new AtsCompanyHrContact();

        if (! $hr) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'HR contact not found for this company.',
                    null
                ),
                404
            );
        }

        $isNew =
            ! $hr->exists;

        $auditBeforeUpdate =
            ! $isNew
                ? $this->buildHrAuditSnapshot(
                    (int) $hr->id
                )
                : null;

        /*
        |--------------------------------------------------------------------------
        | Primary HR Validation Before Updating Anything
        |--------------------------------------------------------------------------
        |
        | Existing primary HR cannot make itself non-primary.
        | Another HR must first be made primary.
        |
        */
        if (
            ! $isNew
            &&
            (bool) $hr->is_primary
            &&
            $request->has('is_primary')
            &&
            ! $request->boolean('is_primary')
        ) {
            $totalHrContacts =
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->count();

            DB::rollBack();

            if ($totalHrContacts === 1) {
                return response()->json(
                    data_res(
                        422,
                        'This is the only HR contact in this company and must remain primary.',
                        [
                            'company_id' =>
                                (int) $companyId,

                            'hr_contact_id' =>
                                $hr->id,

                            'is_primary' =>
                                true,

                            'total_hr_contacts' =>
                                1,
                        ]
                    ),
                    422
                );
            }

            return response()->json(
                data_res(
                    422,
                    'You are already a primary HR of this company. You cannot make this HR non-primary until another HR is made primary.',
                    [
                        'company_id' =>
                            (int) $companyId,

                        'hr_contact_id' =>
                            $hr->id,

                        'is_primary' =>
                            true,

                        'total_hr_contacts' =>
                            $totalHrContacts,
                    ]
                ),
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Create / Update Basic Details
        |--------------------------------------------------------------------------
        */

        if ($isNew) {
            $hr->company_id =
                $companyId;

            $hr->created_by =
                $request->user()?->id
                ?? auth()->id();
        } else {
            $hr->updated_by =
                $request->user()?->id
                ?? auth()->id();
        }

        $hr->full_name =
            trim(
                $request->full_name
            );

        $hr->work_email =
            strtolower(
                trim(
                    $request->work_email
                )
            );

        $hr->designation =
            trim(
                $request->designation
            );

        $hr->status =
            $request->status;

        $hr->hiring_updates =
            $request->boolean(
                'hiring_updates'
            );

        $hr->interview_coordination =
            $request->boolean(
                'interview_coordination'
            );

        $hr->offer_communication =
            $request->boolean(
                'offer_communication'
            );

        $hr->comment =
            $request->comment;

        /*
        |--------------------------------------------------------------------------
        | Primary HR Management
        |--------------------------------------------------------------------------
        |
        | Scenario 1:
        | First HR of company => automatically primary.
        |
        | Scenario 2:
        | New HR + is_primary=true => all others become non-primary.
        |
        | Scenario 3:
        | Existing non-primary + is_primary=true => all others become non-primary.
        |
        | Scenario 4:
        | Existing primary + is_primary=true => remains primary.
        |
        | Scenario 5:
        | Existing primary + is_primary=false => already blocked above.
        |
        | Scenario 6:
        | Existing non-primary + is_primary=false => remains non-primary.
        |
        */

        if ($isNew) {
            $hasPrimary =
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->where(
                        'is_primary',
                        true
                    )
                    ->lockForUpdate()
                    ->exists();

            if (! $hasPrimary) {
                /*
                 * First HR in company.
                 * Always primary, even if frontend sends false.
                 */
                $hr->is_primary =
                    true;
            } elseif (
                $request->boolean(
                    'is_primary'
                )
            ) {
                /*
                 * New HR explicitly selected as primary.
                 */
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->update([
                        'is_primary' =>
                            false,
                    ]);

                $hr->is_primary =
                    true;
            } else {
                /*
                 * Company already has a primary HR.
                 */
                $hr->is_primary =
                    false;
            }
        } else {
            /*
             * Existing HR.
             */
            if (
                $request->has('is_primary')
                &&
                $request->boolean(
                    'is_primary'
                )
            ) {
                /*
                 * Make selected HR primary.
                 * Every other HR becomes non-primary.
                 */
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->where(
                        'id',
                        '!=',
                        $hr->id
                    )
                    ->update([
                        'is_primary' =>
                            false,
                    ]);

                $hr->is_primary =
                    true;
            }

            /*
             * If is_primary is omitted:
             * preserve current value.
             *
             * If current HR is non-primary and false supplied:
             * preserve false.
             *
             * Current primary + false was blocked above.
             */
        }

        /*
        |--------------------------------------------------------------------------
        | Remove Profile Photo
        |--------------------------------------------------------------------------
        */

        if (
            $request->boolean(
                'remove_profile_photo'
            )
            &&
            $hr->profile_photo_path
        ) {
            if (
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

            $hr->profile_photo_path =
                null;
        }

        /*
        |--------------------------------------------------------------------------
        | Upload / Replace Profile Photo
        |--------------------------------------------------------------------------
        */

        if ($request->hasFile('profile_photo')) {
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

            $hr->profile_photo_path =
                $request
                    ->file('profile_photo')
                    ->store(
                        'companies/' .
                        $companyId .
                        '/hr/profile-photos',
                        'public'
                    );
        }

        $hr->save();

        /*
        |--------------------------------------------------------------------------
        | Hiring Locations
        |--------------------------------------------------------------------------
        */

        AtsCompanyHrLocation::query()
            ->where(
                'hr_contact_id',
                $hr->id
            )
            ->delete();

        foreach (
            $normalizedHiringLocations
            as $index => $location
        ) {
            AtsCompanyHrLocation::create([
                'hr_contact_id' =>
                    $hr->id,

                'hiring_scope' =>
                    $location[
                        'hiring_scope'
                    ],

                'city' =>
                    $location[
                        'city'
                    ],

                'state' =>
                    $location[
                        'state'
                    ],

                'area' =>
                    $location[
                        'area'
                    ],

                'sort_order' =>
                    $index + 1,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Mobile Numbers
        |--------------------------------------------------------------------------
        */

        AtsCompanyHrMobile::query()
            ->where(
                'hr_contact_id',
                $hr->id
            )
            ->delete();

        foreach (
            $request->mobile_numbers
            as $index => $mobile
        ) {
            AtsCompanyHrMobile::create([
                'hr_contact_id' =>
                    $hr->id,

                'country_code' =>
                    trim(
                        $mobile[
                            'country_code'
                        ]
                    ),

                'mobile_number' =>
                    trim(
                        $mobile[
                            'mobile_number'
                        ]
                    ),

                'is_primary' =>
                    $index === 0
                    ||
                    (
                        $mobile[
                            'is_primary'
                        ]
                        ?? false
                    ),

                'sort_order' =>
                    $index + 1,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Internal Recruiters
        |--------------------------------------------------------------------------
        */

        if (
            $isNew
            ||
            $request->has(
                'internal_recruiter_ids'
            )
        ) {
            $internalRecruiterIds =
                collect(
                    $request->input(
                        'internal_recruiter_ids',
                        []
                    )
                )
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

            $hr
                ->internalRecruiters()
                ->sync(
                    $internalRecruiterIds
                );
        }

        $auditAfterSave =
            $this->buildHrAuditSnapshot(
                (int) $hr->id
            );

        if ($isNew) {
            AuditLogService::log(
                module: 'company_hr_contacts',
                entityType: 'company_hr_contact',
                entityId: $hr->id,
                action: 'created',
                actor: $request->user(),
                data: [
                    'hr_contact' => [
                        'id' => $hr->id,
                        'company_id' => (int) $companyId,
                        'full_name' => $hr->full_name,
                        'work_email' => $hr->work_email,
                        'created_by' => $hr->created_by,
                    ],
                    'snapshot' => $auditAfterSave,
                ],
                organizationId: $request->user()?->organization_id ?? 1
            );
        } else {
            $auditChangedFields =
                $this->buildHrAuditChangedFields(
                    $auditBeforeUpdate ?? [],
                    $auditAfterSave ?? []
                );

            if (! empty($auditChangedFields)) {
                AuditLogService::log(
                    module: 'company_hr_contacts',
                    entityType: 'company_hr_contact',
                    entityId: $hr->id,
                    action: 'updated',
                    actor: $request->user(),
                    data: [
                        'hr_contact' => [
                            'id' => $hr->id,
                            'company_id' => (int) $companyId,
                            'full_name' => $hr->full_name,
                            'work_email' => $hr->work_email,
                            'created_by' => $hr->created_by,
                            'edited_on_behalf_of' =>
                                $request->user()
                                &&
                                ! empty($hr->created_by)
                                &&
                                (int) $request->user()->id !==
                                (int) $hr->created_by,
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
                    (int) $companyId,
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
                            ? 'company_hr_created'
                            : 'company_hr_updated',

                    type:
                        $isNew
                            ? 'company_hr_created'
                            : 'company_hr_updated',

                    title:
                        $isNew
                            ? 'Company HR Contact Created'
                            : 'Company HR Contact Updated',

                    message:
                        $isNew
                            ? 'HR contact "' .
                                $hr->full_name .
                                '" has been added to company "' .
                                $company->company_name .
                                '".'
                            : 'HR contact "' .
                                $hr->full_name .
                                '" has been updated for company "' .
                                $company->company_name .
                                '".',

                    entityType:
                        'company_hr_contact',

                    entityId:
                        (int) $hr->id,

                    data: [
                        'company_id' =>
                            (int) $companyId,

                        'company_name' =>
                            $company->company_name,

                        'hr_contact_id' =>
                            (int) $hr->id,

                        'hr_contact_name' =>
                            $hr->full_name,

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
                            'company_hr_contact',

                        'company_id' =>
                            (int) $companyId,

                        'hr_contact_id' =>
                            (int) $hr->id,

                        'tab' =>
                            'hr_contacts',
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
                    ? 'HR contact created successfully.'
                    : 'HR contact updated successfully.',
                $this->formatHr(
                    $hr->id
                )
            ),
            200
        );

    } catch (\Throwable $e) {
        DB::rollBack();

        Log::error(
            'Company HR save error: ' .
            $e->getMessage(),
            [
                'company_id' =>
                    $companyId,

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

    public function show(
        $companyId,
        $hrId
    ) {
        $hr =
            AtsCompanyHrContact::query()
                ->where(
                    'id',
                    $hrId
                )
                ->where(
                    'company_id',
                    $companyId
                )
                ->first();

        if (! $hr) {
            return response()->json(
                data_res(
                    404,
                    'HR contact not found for this company.',
                    null
                ),
                404
            );
        }

        $hrData =
            $this->formatHr(
                $hr->id
            );

        $currentUser =
            request()->user();

        $hrData['audit_log'] =
            $currentUser
            &&
            $currentUser->hasRole('super-admin')
                ? AuditLogService::getEntityLog(
                    organizationId:
                        $currentUser->organization_id
                        ?? 1,

                    module:
                        'company_hr_contacts',

                    entityType:
                        'company_hr_contact',

                    entityId:
                        $hr->id
                )
                : null;

        return response()->json(
            data_res(
                200,
                'HR contact fetched successfully.',
                $hrData
            ),
            200
        );
    }

 public function setPrimary(
    Request $request,
    $companyId,
    $hrId
) {
    DB::beginTransaction();

    try {

        /*
        |--------------------------------------------------------------------------
        | Company
        |--------------------------------------------------------------------------
        */

        $company =
            AtsCompany::query()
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

        /*
        |--------------------------------------------------------------------------
        | HR Contact
        |--------------------------------------------------------------------------
        */

        $hr =
            AtsCompanyHrContact::query()
                ->where(
                    'id',
                    $hrId
                )
                ->where(
                    'company_id',
                    $companyId
                )
                ->lockForUpdate()
                ->first();

        if (! $hr) {

            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'HR contact not found for this company.',
                    null
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Total HR Contacts In Company
        |--------------------------------------------------------------------------
        */

        $totalHrContacts =
            AtsCompanyHrContact::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->count();

        /*
        |--------------------------------------------------------------------------
        | Already Primary
        |--------------------------------------------------------------------------
        |
        | This API means "make this HR primary".
        |
        | It must NOT toggle primary true/false.
        |--------------------------------------------------------------------------
        */

        if ($hr->is_primary) {

            DB::rollBack();

            /*
            |--------------------------------------------------------------------------
            | Only HR In Company
            |--------------------------------------------------------------------------
            */

            if ($totalHrContacts === 1) {

                return response()->json(
                    data_res(
                        422,
                        'This is the only HR contact in this company and must remain primary.',
                        [
                            'company_id' =>
                                (int) $companyId,

                            'hr_contact_id' =>
                                $hr->id,

                            'is_primary' =>
                                true,

                            'total_hr_contacts' =>
                                1,
                        ]
                    ),
                    422
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Multiple HRs But Selected HR Already Primary
            |--------------------------------------------------------------------------
            */

            return response()->json(
                data_res(
                    422,
                    'This HR contact is already primary. Make another HR contact primary to change the current primary HR.',
                    [
                        'company_id' =>
                            (int) $companyId,

                        'hr_contact_id' =>
                            $hr->id,

                        'is_primary' =>
                            true,

                        'total_hr_contacts' =>
                            $totalHrContacts,
                    ]
                ),
                422
            );
        }

        $auditBeforeSelected =
            $this->buildHrAuditSnapshot(
                (int) $hr->id
            );

        $previousPrimary =
            AtsCompanyHrContact::query()
                ->where(
                    'company_id',
                    $companyId
                )
                ->where(
                    'is_primary',
                    true
                )
                ->where(
                    'id',
                    '!=',
                    $hr->id
                )
                ->first();

        $auditBeforePreviousPrimary =
            $previousPrimary
                ? $this->buildHrAuditSnapshot(
                    (int) $previousPrimary->id
                )
                : null;

        /*
        |--------------------------------------------------------------------------
        | Make Every Other HR Non-Primary
        |--------------------------------------------------------------------------
        */

        AtsCompanyHrContact::query()
            ->where(
                'company_id',
                $companyId
            )
            ->where(
                'id',
                '!=',
                $hr->id
            )
            ->update([
                'is_primary' =>
                    false,
            ]);

        /*
        |--------------------------------------------------------------------------
        | Make Selected HR Primary
        |--------------------------------------------------------------------------
        */

        $hr->is_primary =
            true;

        $hr->updated_by =
            $request->user()?->id
            ?? auth()->id();

        $hr->save();

        $auditAfterSelected =
            $this->buildHrAuditSnapshot(
                (int) $hr->id
            );

        $selectedChangedFields =
            $this->buildHrAuditChangedFields(
                $auditBeforeSelected ?? [],
                $auditAfterSelected ?? []
            );

        if (! empty($selectedChangedFields)) {
            AuditLogService::log(
                module: 'company_hr_contacts',
                entityType: 'company_hr_contact',
                entityId: $hr->id,
                action: 'primary_updated',
                actor: $request->user(),
                data: [
                    'hr_contact' => [
                        'id' => $hr->id,
                        'company_id' => (int) $companyId,
                        'full_name' => $hr->full_name,
                        'created_by' => $hr->created_by,
                        'edited_on_behalf_of' =>
                            $request->user()
                            &&
                            ! empty($hr->created_by)
                            &&
                            (int) $request->user()->id !==
                            (int) $hr->created_by,
                    ],
                    'changed_fields' => $selectedChangedFields,
                ],
                organizationId: $request->user()?->organization_id ?? 1
            );
        }

        if ($previousPrimary) {
            $auditAfterPreviousPrimary =
                $this->buildHrAuditSnapshot(
                    (int) $previousPrimary->id
                );

            $previousPrimaryChangedFields =
                $this->buildHrAuditChangedFields(
                    $auditBeforePreviousPrimary ?? [],
                    $auditAfterPreviousPrimary ?? []
                );

            if (! empty($previousPrimaryChangedFields)) {
                AuditLogService::log(
                    module: 'company_hr_contacts',
                    entityType: 'company_hr_contact',
                    entityId: $previousPrimary->id,
                    action: 'primary_updated',
                    actor: $request->user(),
                    data: [
                        'hr_contact' => [
                            'id' => $previousPrimary->id,
                            'company_id' => (int) $companyId,
                            'full_name' => $previousPrimary->full_name,
                            'created_by' => $previousPrimary->created_by,
                            'edited_on_behalf_of' =>
                                $request->user()
                                &&
                                ! empty($previousPrimary->created_by)
                                &&
                                (int) $request->user()->id !==
                                (int) $previousPrimary->created_by,
                        ],
                        'changed_fields' => $previousPrimaryChangedFields,
                    ],
                    organizationId: $request->user()?->organization_id ?? 1
                );
            }
        }

        DB::commit();

        $companyNotificationUserIds =
            $this->companyNotificationUserIds(
                (int) $companyId,
                $request->user()?->id
            );

        if (! empty($companyNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $companyNotificationUserIds,

                module:
                    'companies',

                process:
                    'company_primary_hr_updated',

                type:
                    'company_primary_hr_updated',

                title:
                    'Primary HR Contact Updated',

                message:
                    '"' .
                    $hr->full_name .
                    '" is now the primary HR contact for company "' .
                    $company->company_name .
                    '".',

                entityType:
                    'company_hr_contact',

                entityId:
                    (int) $hr->id,

                data: [
                    'company_id' =>
                        (int) $companyId,

                    'company_name' =>
                        $company->company_name,

                    'hr_contact_id' =>
                        (int) $hr->id,

                    'hr_contact_name' =>
                        $hr->full_name,

                    'is_primary' =>
                        true,
                ],

                redirectData: [
                    'module' =>
                        'companies',

                    'screen' =>
                        'company_hr_contact',

                    'company_id' =>
                        (int) $companyId,

                    'hr_contact_id' =>
                        (int) $hr->id,

                    'tab' =>
                        'hr_contacts',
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
                'Primary HR contact updated successfully.',
                $this->formatHr(
                    $hr->id
                )
            ),
            200
        );

    } catch (\Throwable $e) {

        DB::rollBack();

        Log::error(
            'Set primary HR error: ' .
            $e->getMessage(),
            [
                'company_id' =>
                    $companyId,

                'hr_contact_id' =>
                    $hrId,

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

    public function destroy(
        Request $request,
        $companyId,
        $hrId
    ) {
        DB::beginTransaction();

        try {
            $hr =
                AtsCompanyHrContact::query()
                    ->where(
                        'id',
                        $hrId
                    )
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->lockForUpdate()
                    ->first();

            if (! $hr) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'HR contact not found for this company.',
                        null
                    ),
                    404
                );
            }

            $auditBeforeDelete =
                $this->buildHrAuditSnapshot(
                    (int) $hr->id
                );

            $wasPrimary =
                (bool)
                $hr->is_primary;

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

            $companyNotificationUserIds =
                $this->companyNotificationUserIds(
                    (int) $companyId,
                    $request->user()?->id
                );

            $deletedHrName =
                $hr->full_name;

            $hr->delete();

            if ($wasPrimary) {
                $nextPrimary =
                    AtsCompanyHrContact::query()
                        ->where(
                            'company_id',
                            $companyId
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->orderBy('id')
                        ->first();

                if ($nextPrimary) {
                    $nextPrimary->update([
                        'is_primary' =>
                            true,

                        'updated_by' =>
                            $request->user()?->id
                            ?? auth()->id(),
                    ]);
                }
            }

            AuditLogService::log(
                module: 'company_hr_contacts',
                entityType: 'company_hr_contact',
                entityId: (int) $hrId,
                action: 'deleted',
                actor: $request->user(),
                data: [
                    'hr_contact' => [
                        'id' => (int) $hrId,
                        'company_id' => (int) $companyId,
                        'full_name' => $auditBeforeDelete['full_name'] ?? null,
                        'work_email' => $auditBeforeDelete['work_email'] ?? null,
                        'created_by' => $auditBeforeDelete['created_by'] ?? null,
                    ],
                    'snapshot' => $auditBeforeDelete,
                ],
                organizationId: $request->user()?->organization_id ?? 1
            );

            DB::commit();

            if (! empty($companyNotificationUserIds)) {
                AtsNotificationService::sendToUsers(
                    userIds:
                        $companyNotificationUserIds,

                    module:
                        'companies',

                    process:
                        'company_hr_deleted',

                    type:
                        'company_hr_deleted',

                    title:
                        'Company HR Contact Deleted',

                    message:
                        'HR contact "' .
                        $deletedHrName .
                        '" has been deleted.',

                    entityType:
                        'company_hr_contact',

                    entityId:
                        (int) $hrId,

                    data: [
                        'company_id' =>
                            (int) $companyId,

                        'hr_contact_id' =>
                            (int) $hrId,

                        'hr_contact_name' =>
                            $deletedHrName,
                    ],

                    redirectData: [
                        'module' =>
                            'companies',

                        'screen' =>
                            'company_preview',

                        'company_id' =>
                            (int) $companyId,

                        'tab' =>
                            'hr_contacts',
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
                    'HR contact deleted successfully.',
                    null
                ),
                200
            );

        } catch (\Throwable $e) {
            DB::rollBack();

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

    private function buildHrAuditSnapshot(
        int $hrId
    ): ?array {
        $hr =
            AtsCompanyHrContact::query()
                ->with([
                    'mobiles',
                    'locations',
                    'internalRecruiters:id',
                ])
                ->withCount('comments')
                ->find($hrId);

        if (! $hr) {
            return null;
        }

        $mobileNumbers =
            $hr->mobiles
                ->map(
                    fn ($mobile) => [
                        'country_code' =>
                            $mobile->country_code,

                        'mobile_number' =>
                            $mobile->mobile_number,

                        'is_primary' =>
                            (bool) $mobile->is_primary,

                        'sort_order' =>
                            (int) $mobile->sort_order,
                    ]
                )
                ->sortBy('sort_order')
                ->values()
                ->all();

        $hiringLocations =
            $hr->locations
                ->map(
                    fn ($location) => [
                        'hiring_scope' =>
                            $location->hiring_scope,

                        'city' =>
                            $location->city,

                        'state' =>
                            $location->state,

                        'area' =>
                            $location->area,

                        'sort_order' =>
                            (int) $location->sort_order,
                    ]
                )
                ->sortBy('sort_order')
                ->values()
                ->all();

        $internalRecruiterIds =
            $hr->internalRecruiters
                ->pluck('id')
                ->map(
                    fn ($id) =>
                        (int) $id
                )
                ->sort()
                ->values()
                ->all();

        return [
            'id' =>
                (int) $hr->id,

            'company_id' =>
                (int) $hr->company_id,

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

            'profile_photo_path' =>
                $hr->profile_photo_path,

            'hiring_updates' =>
                (bool) $hr->hiring_updates,

            'interview_coordination' =>
                (bool) $hr->interview_coordination,

            'offer_communication' =>
                (bool) $hr->offer_communication,

            'comment' =>
                $hr->comment,

            'created_by' =>
                $hr->created_by
                    ? (int) $hr->created_by
                    : null,

            'mobile_numbers' =>
                $mobileNumbers,

            'hiring_locations' =>
                $hiringLocations,

            'internal_recruiter_ids' =>
                $internalRecruiterIds,

            'comments_count' =>
                (int) $hr->comments_count,
        ];
    }

    private function buildHrAuditChangedFields(
        array $before,
        array $after
    ): array {
        $changedFields = [];

        $keys =
            collect(
                array_keys($before)
            )
                ->merge(
                    array_keys($after)
                )
                ->unique()
                ->values();

        foreach ($keys as $key) {
            $oldValue =
                $before[$key]
                ?? null;

            $newValue =
                $after[$key]
                ?? null;

            if ($oldValue === $newValue) {
                continue;
            }

            $changedFields[$key] = [
                'old' =>
                    $oldValue,

                'new' =>
                    $newValue,
            ];
        }

        return $changedFields;
    }

    private function normalizeBoolean(
    Request $request,
    string $key
): void {
    if (! $request->has($key)) {
        return;
    }

    $value =
        $request->input($key);

    if (is_bool($value)) {
        return;
    }

    if (is_int($value)) {
        $request->merge([
            $key => $value === 1,
        ]);

        return;
    }

    if (is_string($value)) {
        $normalized =
            strtolower(
                trim($value)
            );

        if (
            in_array(
                $normalized,
                [
                    '1',
                    'true',
                    'yes',
                    'on',
                ],
                true
            )
        ) {
            $request->merge([
                $key => true,
            ]);

            return;
        }

        if (
            in_array(
                $normalized,
                [
                    '0',
                    'false',
                    'no',
                    'off',
                    '',
                ],
                true
            )
        ) {
            $request->merge([
                $key => false,
            ]);
        }
    }
}

    private function formatHr(
        int $hrId
    ): ?array {
       $hr =
    AtsCompanyHrContact::with([
       'company.internalOwners:id,first_name,last_name,email,mobile_number,status,avatar',

'internalRecruiters:id,first_name,last_name,email,mobile_number,status,avatar',

        'mobiles',

        'locations',

        'comments.commenter:id,first_name,last_name,email,avatar',
    ])
        ->find(
            $hrId
        );

        if (! $hr) {
            return null;
        }

        return [
            'id' =>
                $hr->id,

            'company' =>
                $hr->company
                    ? [
                        'id' =>
                            $hr->company->id,

                        'company_code' =>
                            $hr->company->company_code,

                        'company_name' =>
                            $hr->company->company_name,

                        'legal_name' =>
                            $hr->company->legal_name,

                        'industry' =>
                            $hr->company->industry,

                        'website' =>
                            $hr->company->website,

                        'address' =>
                            $hr->company->address,

                        'company_logo_url' =>
                            $hr->company->company_logo_path
                                ? asset(
                                    'storage/' .
                                    $hr
                                        ->company
                                        ->company_logo_path
                                )
                                : null,

                        'status' =>
                            $hr->company->status,

                       'internal_owners' => $hr->company->internalOwners
    ->map(fn ($user) => [
        'id' => $user->id,
        'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
        'email' => $user->email,
        'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),
        'mobile_number' => $user->mobile_number,
        'status' => $user->status,
        'is_super_admin_default' => (int) $user->id === 1,
    ])
    ->values(),
                    ]
                    : null,

            'full_name' =>
                $hr->full_name,

            'work_email' =>
                $hr->work_email,

            'designation' =>
                $hr->designation,

            'status' =>
                $hr->status,

            'is_primary' =>
                (bool)
                $hr->is_primary,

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

            'internal_recruiters' => $hr->internalRecruiters
    ->map(fn ($user) => [
        'id' => $user->id,
        'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
        'email' => $user->email,
        'profile_image' => app(UserAvatarService::class)->cachedAvatarUrl($user),
        'mobile_number' => $user->mobile_number,
        'status' => $user->status,
    ])
    ->values(),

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
            'hiring_scope' =>
                optional(
                    $hr->locations->first()
                )->hiring_scope,

            'area' =>
                optional(
                    $hr->locations->first()
                )->hiring_scope === 'pan_india'
                    ? $hr->locations
                        ->pluck('area')
                        ->filter()
                        ->values()
                    : null,

            ...(
                optional(
                    $hr->locations->first()
                )->hiring_scope !== 'pan_india'
                    ? [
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
                                            $location->city .
                                            ', ' .
                                            $location->state,
                                    ]
                                )
                                ->values(),
                    ]
                    : []
            ),

            'comments_count' =>
                $hr->comments->count(),

            'comments' =>
                $hr->comments
                    ->take(10)
                    ->map(fn ($comment) => $this->formatHrComment($comment))
                    ->values(),

            'has_more_comments' =>
                $hr->comments->count() > 10,

            'comment' =>
                $hr->comment,

            'created_at' =>
                $hr->created_at,

            'updated_at' =>
                $hr->updated_at,
        ];
    }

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

    public function addComment(
    Request $request,
    int $companyId,
    int $hrId
) {
    try {

        $company = AtsCompany::query()
            ->where('id', $companyId)
            ->first();

        if (!$company) {
            return response()->json([
                'status' => 404,
                'message' => 'Company not found.',
                'data' => null,
            ], 404);
        }

        $hr = AtsCompanyHrContact::query()
            ->where('id', $hrId)
            ->where('company_id', $companyId)
            ->first();

        if (!$hr) {
            return response()->json([
                'status' => 404,
                'message' => 'HR contact not found for this company.',
                'data' => null,
            ], 404);
        }

        $validator = Validator::make(
            $request->all(),
            [
                'comment' => [
                    'required',
                    'string',
                    'max:5000',
                ],
            ]
        );

    if ($validator->fails()) {
    return response()->json([
        'status' => 422,
        'message' => $validator->errors()->first(),
        'data' => $validator->errors(),
    ], 422);
}

        $comment = AtsCompanyHrComment::create([
            'hr_contact_id' => $hr->id,
            'commented_by' => $request->user()->id,
            'comment' => trim($request->comment),
        ]);

        $comment->load([
            'commenter:id,first_name,last_name,email,avatar',
        ]);

        AuditLogService::log(
            module: 'company_hr_contacts',
            entityType: 'company_hr_contact',
            entityId: $hr->id,
            action: 'comment_added',
            actor: $request->user(),
            data: [
                'hr_contact' => [
                    'id' => $hr->id,
                    'company_id' => (int) $companyId,
                    'full_name' => $hr->full_name,
                    'created_by' => $hr->created_by,
                ],
                'comment' => [
                    'id' => $comment->id,
                    'comment' => $comment->comment,
                    'commented_by' => $comment->commented_by,
                ],
            ],
            organizationId: $request->user()?->organization_id ?? 1
        );

        $companyNotificationUserIds =
            $this->companyNotificationUserIds(
                (int) $companyId,
                $request->user()?->id
            );

        if (! empty($companyNotificationUserIds)) {
            AtsNotificationService::sendToUsers(
                userIds:
                    $companyNotificationUserIds,

                module:
                    'companies',

                process:
                    'company_hr_comment_added',

                type:
                    'company_hr_comment_added',

                title:
                    'HR Comment Added',

                message:
                    'A comment has been added for HR contact "' .
                    $hr->full_name .
                    '" at company "' .
                    $company->company_name .
                    '".',

                entityType:
                    'company_hr_contact',

                entityId:
                    (int) $hr->id,

                data: [
                    'company_id' =>
                        (int) $companyId,

                    'company_name' =>
                        $company->company_name,

                    'hr_contact_id' =>
                        (int) $hr->id,

                    'hr_contact_name' =>
                        $hr->full_name,

                    'comment_id' =>
                        (int) $comment->id,
                ],

                redirectData: [
                    'module' =>
                        'companies',

                    'screen' =>
                        'company_hr_contact',

                    'company_id' =>
                        (int) $companyId,

                    'hr_contact_id' =>
                        (int) $hr->id,

                    'tab' =>
                        'comments',
                ],

                organizationId:
                    $request->user()?->organization_id
                    ?? 1,

                createdBy:
                    $request->user()?->id
            );
        }

      return response()->json([
    'status' => 200,
    'message' => 'Comment added successfully.',
    'data' => $this->formatHrComment($comment),
], 200);
    } catch (\Throwable $e) {

        report($e);

        return response()->json([
            'status' => 500,
            'message' => 'Oops! Something went wrong. Please try again later.',
            'data' => [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ],
        ], 500);
    }
}

public function comments(
    Request $request,
    int $companyId,
    int $hrId
) {
    try {
        $validator = Validator::make(
            $request->all(),
            [
                'search' => 'nullable|string|max:255',
                'sort_by' => 'nullable|in:a_to_z,z_to_a,new_to_old,old_to_new',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date|after_or_equal:from_date',
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:1|max:100',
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

        $company = AtsCompany::query()
            ->select(['id', 'company_name'])
            ->find($companyId);

        if (! $company) {
            return response()->json(
                data_res(404, 'Company not found.', null),
                404
            );
        }

        $hr = AtsCompanyHrContact::query()
            ->where('id', $hrId)
            ->where('company_id', $companyId)
            ->first();

        if (! $hr) {
            return response()->json(
                data_res(404, 'HR contact not found for this company.', null),
                404
            );
        }

        $query = AtsCompanyHrComment::query()
            ->where('hr_contact_id', $hr->id)
            ->with([
                'commenter:id,first_name,last_name,email,avatar',
            ]);

        if ($request->filled('search')) {
    $search = trim((string) $request->search);

    $query->where(function ($q) use ($search) {
        $q->where('comment', 'like', "%{$search}%")
            ->orWhereHas('commenter', function ($userQuery) use ($search) {
                $userQuery
                    ->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) LIKE ?",
                        ["%{$search}%"]
                    );

                if (preg_match('/^[0-9]{10}$/D', $search) === 1) {
                    $userQuery->orWhere('mobile_number', '=', $search);
                }
            });
    });
}

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        switch ($request->get('sort_by', 'new_to_old')) {
            case 'old_to_new':
                $query->orderBy('created_at', 'asc')->orderBy('id', 'asc');
                break;

            case 'a_to_z':
                $query->orderBy('comment', 'asc')->orderBy('id', 'asc');
                break;

            case 'z_to_a':
                $query->orderBy('comment', 'desc')->orderBy('id', 'desc');
                break;

            case 'new_to_old':
            default:
                $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
                break;
        }

        $perPage = max(
            1,
            min(100, (int) $request->get('per_page', 10))
        );

        $comments = $query->paginate($perPage);

        return response()->json(
            data_res(
                200,
                'HR comments fetched successfully.',
                [
                    'company' => [
                        'id' => $company->id,
                        'name' => $company->company_name,
                    ],
                    'hr_contact' => [
                        'id' => $hr->id,
                        'full_name' => $hr->full_name,
                    ],
                    'comments' => collect($comments->items())
                        ->map(fn ($comment) => $this->formatHrComment($comment))
                        ->values(),
                    'pagination' => [
                        'current_page' => $comments->currentPage(),
                        'per_page' => $comments->perPage(),
                        'total' => $comments->total(),
                        'last_page' => $comments->lastPage(),
                        'from' => $comments->firstItem(),
                        'to' => $comments->lastItem(),
                        'has_more_pages' => $comments->hasMorePages(),
                        'next_page_url' => $comments->nextPageUrl(),
                        'prev_page_url' => $comments->previousPageUrl(),
                    ],
                ]
            ),
            200
        );
    } catch (\Throwable $e) {
        Log::error(
            'HR comments listing error: ' . $e->getMessage(),
            [
                'company_id' => $companyId,
                'hr_contact_id' => $hrId,
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                'Oops! Something went wrong. Please try again later.',
                [
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]
            ),
            500
        );
    }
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
            'datetime' => optional(
                $comment->created_at
            )->format('Y-m-d H:i:s'),

            'date' => optional(
                $comment->created_at
            )->format('Y-m-d'),

            'display_date' => optional(
                $comment->created_at
            )->format('M d, Y'),

            'time' => optional(
                $comment->created_at
            )->format('h:i A'),

            'display' => optional(
                $comment->created_at
            )->format('M d, Y \a\t h:i A'),
        ],
    ];
}

public function import(
    Request $request,
    $companyId
) {
    $validator = Validator::make(
        $request->all(),
        [
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls',
                'max:10240',
            ],
        ]
    );

    if ($validator->fails()) {
        $importErrors = [];

        foreach (
            $validator->errors()->messages()
            as $field => $messages
        ) {
            foreach ($messages as $message) {
                $importErrors[] = [
                    'row' => null,
                    'field' => $field,
                    'message' => $message,
                ];
            }
        }

        return $this->importValidationResponse(
            $importErrors
        );
    }

    $company = AtsCompany::query()
        ->where('id', $companyId)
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

    try {
        $spreadsheet = IOFactory::load(
            $request
                ->file('file')
                ->getRealPath()
        );

        $sheet = $spreadsheet
            ->getActiveSheet();

        $rows = $sheet->toArray(
            null,
            true,
            true,
            false
        );

        if (count($rows) < 2) {
            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'file',
                    'message' => 'The import file does not contain any HR records.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Excel Headers
        |--------------------------------------------------------------------------
        */

        $requiredHeaders = [
            'full_name',
            'work_email',
            'designation',
            'is_primary',
            'mobile_numbers',
            'hiring_scope',
            'hiring_locations',
            'area',
            'internal_recruiter_emails',
            'hiring_updates',
            'interview_coordination',
            'offer_communication',
            'comment',
        ];

        $headers = collect($rows[0])
            ->map(
                fn ($header) =>
                    strtolower(
                        trim(
                            (string) $header
                        )
                    )
            )
            ->values()
            ->all();

        if ($headers !== $requiredHeaders) {
            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'headers',
                    'message' => 'Invalid HR import file format.',
                    'expected_headers' => $requiredHeaders,
                    'received_headers' => $headers,
                ],
            ]);
        }

        unset($rows[0]);

        $preparedRows = [];
        $errors = [];
        $requestedPrimaryRows = [];
        $excelEmails = [];
        $excelMobiles = [];

        foreach (
            array_values($rows)
            as $index => $row
        ) {
            $excelRowNumber =
                $index + 2;

            /*
            |--------------------------------------------------------------------------
            | Ignore Empty Rows
            |--------------------------------------------------------------------------
            */

            $hasData = collect($row)
                ->filter(
                    fn ($value) =>
                        trim(
                            (string) $value
                        ) !== ''
                )
                ->isNotEmpty();

            if (! $hasData) {
                continue;
            }

            $data = array_combine(
                $requiredHeaders,
                $row
            );

            /*
            |--------------------------------------------------------------------------
            | Basic Fields
            |--------------------------------------------------------------------------
            */

            $fullName = trim(
                (string)
                ($data['full_name'] ?? '')
            );

            $workEmail = strtolower(
                trim(
                    (string)
                    ($data['work_email'] ?? '')
                )
            );

            $designation = trim(
                (string)
                ($data['designation'] ?? '')
            );

            $commentValue =
                $data['comment']
                ?? null;

            $comment =
                $commentValue === null
                    ? null
                    : trim(
                        (string)
                        $commentValue
                    );

            if ($comment === '') {
                $comment = null;
            }

            /*
            |--------------------------------------------------------------------------
            | Full Name
            |--------------------------------------------------------------------------
            */

            if ($fullName === '') {
                $errors[] = [
                    'row' =>
                        $excelRowNumber,

                    'field' =>
                        'full_name',

                    'message' =>
                        'Full name is required.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Work Email
            |--------------------------------------------------------------------------
            */

            if (
                $workEmail === ''
                ||
                ! filter_var(
                    $workEmail,
                    FILTER_VALIDATE_EMAIL
                )
            ) {
                $errors[] = [
                    'row' =>
                        $excelRowNumber,

                    'field' =>
                        'work_email',

                    'message' =>
                        'A valid work email is required.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Designation
            |--------------------------------------------------------------------------
            */

            if ($designation === '') {
                $errors[] = [
                    'row' =>
                        $excelRowNumber,

                    'field' =>
                        'designation',

                    'message' =>
                        'Designation is required.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Duplicate Work Email Inside Excel
            |--------------------------------------------------------------------------
            */

            if ($workEmail !== '') {
                if (
                    in_array(
                        $workEmail,
                        $excelEmails,
                        true
                    )
                ) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            'work_email',

                        'message' =>
                            'Duplicate HR work email found in Excel: ' .
                            $workEmail,
                    ];
                }

                $excelEmails[] =
                    $workEmail;
            }

            /*
            |--------------------------------------------------------------------------
            | Existing HR In Same Company
            |--------------------------------------------------------------------------
            |
            | Same company + work_email means the same HR contact.
            | Do not treat it as a duplicate import error. The existing HR record
            | will be updated with the latest details from the Excel row.
            |
            */

            $existingHrId = null;

            if (
                $workEmail !== ''
                &&
                filter_var(
                    $workEmail,
                    FILTER_VALIDATE_EMAIL
                )
            ) {
                $existingHrId =
                    AtsCompanyHrContact::query()
                        ->where(
                            'company_id',
                            $companyId
                        )
                        ->whereRaw(
                            'LOWER(work_email) = ?',
                            [
                                strtolower(
                                    $workEmail
                                ),
                            ]
                        )
                        ->value('id');

                $existingHrId =
                    $existingHrId
                        ? (int) $existingHrId
                        : null;
            }

            /*
            |--------------------------------------------------------------------------
            | Primary HR
            |--------------------------------------------------------------------------
            */

            $isPrimary =
                $this->importBoolean(
                    $data['is_primary']
                    ?? null
                );

            if ($isPrimary === true) {
                $requestedPrimaryRows[] =
                    $excelRowNumber;
            }

            /*
            |--------------------------------------------------------------------------
            | Communication Preferences
            |--------------------------------------------------------------------------
            */

            $hiringUpdates =
                $this->importBoolean(
                    $data['hiring_updates']
                    ?? null
                );

            $interviewCoordination =
                $this->importBoolean(
                    $data[
                        'interview_coordination'
                    ]
                    ?? null
                );

            $offerCommunication =
                $this->importBoolean(
                    $data[
                        'offer_communication'
                    ]
                    ?? null
                );

            /*
            |--------------------------------------------------------------------------
            | Mobile Numbers
            |--------------------------------------------------------------------------
            |
            | Excel:
            |
            | 9876543210|9876543211
            |
            | Country code +91 added automatically.
            |
            */

            $mobileNumbers =
                $this->parseImportMobiles(
                    $data[
                        'mobile_numbers'
                    ]
                    ?? ''
                );

            if (empty($mobileNumbers)) {
                $errors[] = [
                    'row' =>
                        $excelRowNumber,

                    'field' =>
                        'mobile_numbers',

                    'message' =>
                        'At least one valid 10 digit mobile number is required.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Duplicate Mobile Validation
            |--------------------------------------------------------------------------
            |
            | 1. Duplicate mobile inside same Excel
            | 2. Mobile already exists in HR mobile table
            |
            */

            foreach (
                $mobileNumbers
                as $mobileNumber
            ) {
                $mobileKey =
                    '+91-' .
                    $mobileNumber;

                /*
                |--------------------------------------------------------------------------
                | Duplicate Mobile Inside Excel
                |--------------------------------------------------------------------------
                */

                if (
                    in_array(
                        $mobileKey,
                        $excelMobiles,
                        true
                    )
                ) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            'mobile_numbers',

                        'message' =>
                            'Duplicate HR mobile number found in Excel: +91 ' .
                            $mobileNumber,
                    ];
                }

                $excelMobiles[] =
                    $mobileKey;

                /*
                |--------------------------------------------------------------------------
                | Duplicate Mobile In Database
                |--------------------------------------------------------------------------
                */

                $mobileAlreadyExists =
                    AtsCompanyHrMobile::query()
                        ->where(
                            'country_code',
                            '+91'
                        )
                        ->where(
                            'mobile_number',
                            $mobileNumber
                        )
                        ->whereHas(
                            'hrContact',
                            function ($query) use (
                                $companyId,
                                $existingHrId
                            ) {
                                $query->where(
                                    'company_id',
                                    $companyId
                                );

                                if ($existingHrId) {
                                    $query->where(
                                        'id',
                                        '!=',
                                        $existingHrId
                                    );
                                }
                            }
                        )
                        ->exists();

                if ($mobileAlreadyExists) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            'mobile_numbers',

                        'message' =>
                            'This mobile number already exists with another HR of this company: +91 ' .
                            $mobileNumber,
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Hiring Scope / Hiring Locations / Area
            |--------------------------------------------------------------------------
            |
            | specific:
            |   hiring_locations is required in City:State format.
            |   area is ignored and stored as NULL.
            |
            | pan_india:
            |   area is required and can contain one or more allowed areas separated
            |   by |. hiring_locations is ignored and city/state are stored as NULL.
            |
            */

            $hiringScope = strtolower(
                trim(
                    (string) (
                        $data['hiring_scope']
                        ?? ''
                    )
                )
            );

            if (
                ! in_array(
                    $hiringScope,
                    [
                        'specific',
                        'pan_india',
                    ],
                    true
                )
            ) {
                $errors[] = [
                    'row' =>
                        $excelRowNumber,

                    'field' =>
                        'hiring_scope',

                    'message' =>
                        'Hiring scope must be specific or pan_india.',
                ];
            }

            $locations = [];

            if (
                in_array(
                    $hiringScope,
                    [
                        'specific',
                        'pan_india',
                    ],
                    true
                )
            ) {
                $locations =
                    $this->parseImportLocations(
                        $hiringScope,
                        $data['hiring_locations']
                            ?? '',
                        $data['area']
                            ?? ''
                    );

                if (empty($locations)) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            $hiringScope === 'specific'
                                ? 'hiring_locations'
                                : 'area',

                        'message' =>
                            $hiringScope === 'specific'
                                ? 'At least one hiring location is required. Use City:State format.'
                                : 'At least one valid area is required for pan_india hiring scope.',
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiter Emails
            |--------------------------------------------------------------------------
            */

            $internalRecruiterEmails =
                collect(
                    explode(
                        ',',
                        (string)
                        (
                            $data[
                                'internal_recruiter_emails'
                            ]
                            ?? ''
                        )
                    )
                )
                    ->map(
                        fn ($email) =>
                            strtolower(
                                trim(
                                    $email
                                )
                            )
                    )
                    ->filter()
                    ->unique()
                    ->values();

            foreach (
                $internalRecruiterEmails
                as $email
            ) {
                if (
                    ! filter_var(
                        $email,
                        FILTER_VALIDATE_EMAIL
                    )
                ) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            'internal_recruiter_emails',

                        'message' =>
                            'Invalid internal recruiter email: ' .
                            $email,
                    ];
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Resolve Recruiter Emails To User IDs
            |--------------------------------------------------------------------------
            */

            $internalRecruiterIds = [];

            if (
                $internalRecruiterEmails
                    ->isNotEmpty()
            ) {
                $matchedUsers =
                    User::query()
                        ->whereIn(
                            'email',
                            $internalRecruiterEmails
                                ->all()
                        )
                        ->get([
                            'id',
                            'email',
                        ]);

                $matchedEmails =
                    $matchedUsers
                        ->pluck('email')
                        ->map(
                            fn ($email) =>
                                strtolower(
                                    trim(
                                        $email
                                    )
                                )
                        )
                        ->values();

                $missingEmails =
                    $internalRecruiterEmails
                        ->diff(
                            $matchedEmails
                        )
                        ->values();

                foreach (
                    $missingEmails
                    as $missingEmail
                ) {
                    $errors[] = [
                        'row' =>
                            $excelRowNumber,

                        'field' =>
                            'internal_recruiter_emails',

                        'message' =>
                            'Internal recruiter not found in ATS users: ' .
                            $missingEmail,
                    ];
                }

                $internalRecruiterIds =
                    $matchedUsers
                        ->pluck('id')
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->unique()
                        ->values()
                        ->all();
            }

            /*
            |--------------------------------------------------------------------------
            | Prepare Row
            |--------------------------------------------------------------------------
            */

            $preparedRows[] = [
                'excel_row' =>
                    $excelRowNumber,

                'full_name' =>
                    $fullName,

                'work_email' =>
                    $workEmail,

                'existing_hr_id' =>
                    $existingHrId,

                'designation' =>
                    $designation,

                /*
                 * Status is NOT taken from Excel.
                 * Every imported HR is active.
                 */
                'status' =>
                    'active',

                'is_primary' =>
                    $isPrimary === true,

                'mobile_numbers' =>
                    $mobileNumbers,

                'hiring_scope' =>
                    $hiringScope,

                'hiring_locations' =>
                    $locations,

                'internal_recruiter_ids' =>
                    $internalRecruiterIds,

                'internal_recruiter_emails' =>
                    $internalRecruiterEmails
                        ->values()
                        ->all(),

                'hiring_updates' =>
                    $hiringUpdates === true,

                'interview_coordination' =>
                    $interviewCoordination
                    === true,

                'offer_communication' =>
                    $offerCommunication
                    === true,

                'comment' =>
                    $comment,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | No Import Rows
        |--------------------------------------------------------------------------
        */

        if (empty($preparedRows)) {
            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'file',
                    'message' => 'The import file does not contain any HR records.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Only One Primary HR Allowed
        |--------------------------------------------------------------------------
        */

        if (
            count(
                $requestedPrimaryRows
            ) > 1
        ) {
            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'is_primary',
                    'message' => 'More than one row has is_primary=yes. Keep only one primary HR in the import file.',
                    'primary_rows' => $requestedPrimaryRows,
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Stop Complete Import On Any Validation Error
        |--------------------------------------------------------------------------
        */

        if (! empty($errors)) {

            /*
            |--------------------------------------------------------------------------
            | Duplicate Email Errors
            |--------------------------------------------------------------------------
            */

            $duplicateEmailErrors =
                collect($errors)
                    ->filter(
                        function ($error) {
                            return
                                (
                                    $error['field']
                                    ?? null
                                ) ===
                                'work_email'
                                &&
                                str_contains(
                                    strtolower(
                                        (string)
                                        (
                                            $error[
                                                'message'
                                            ]
                                            ?? ''
                                        )
                                    ),
                                    'already exists'
                                );
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Duplicate Mobile Errors
            |--------------------------------------------------------------------------
            */

            $duplicateMobileErrors =
                collect($errors)
                    ->filter(
                        function ($error) {
                            return
                                (
                                    $error['field']
                                    ?? null
                                ) ===
                                'mobile_numbers'
                                &&
                                (
                                    str_contains(
                                        strtolower(
                                            (string)
                                            (
                                                $error[
                                                    'message'
                                                ]
                                                ?? ''
                                            )
                                        ),
                                        'already exists'
                                    )
                                    ||
                                    str_contains(
                                        strtolower(
                                            (string)
                                            (
                                                $error[
                                                    'message'
                                                ]
                                                ?? ''
                                            )
                                        ),
                                        'duplicate'
                                    )
                                );
                        }
                    )
                    ->values();

            /*
            |--------------------------------------------------------------------------
            | Prepare Duplicate Validation Message
            |--------------------------------------------------------------------------
            */

            $validationMessages = [];

            /*
            |--------------------------------------------------------------------------
            | Duplicate Emails Message
            |--------------------------------------------------------------------------
            */

            if (
                $duplicateEmailErrors
                    ->isNotEmpty()
            ) {
                $duplicateEmails =
                    $duplicateEmailErrors
                        ->map(
                            function ($error) {
                                $message =
                                    (string)
                                    (
                                        $error[
                                            'message'
                                        ]
                                        ?? ''
                                    );

                                if (
                                    preg_match(
                                        '/email:\s*(.+)$/i',
                                        $message,
                                        $matches
                                    )
                                ) {
                                    return trim(
                                        $matches[1]
                                    );
                                }

                                return null;
                            }
                        )
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                if (
                    ! empty(
                        $duplicateEmails
                    )
                ) {
                    $validationMessages[] =
                        'HR contacts already exist in this company with emails: ' .
                        implode(
                            ', ',
                            $duplicateEmails
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Duplicate Mobiles Message
            |--------------------------------------------------------------------------
            */

            if (
                $duplicateMobileErrors
                    ->isNotEmpty()
            ) {
                $duplicateMobiles =
                    $duplicateMobileErrors
                        ->map(
                            function ($error) {
                                $message =
                                    (string)
                                    (
                                        $error[
                                            'message'
                                        ]
                                        ?? ''
                                    );

                                if (
                                    preg_match(
                                        '/(\+91\s*\d{10})/',
                                        $message,
                                        $matches
                                    )
                                ) {
                                    return trim(
                                        $matches[1]
                                    );
                                }

                                return null;
                            }
                        )
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                if (
                    ! empty(
                        $duplicateMobiles
                    )
                ) {
                    $validationMessages[] =
                        'HR mobile numbers already exist: ' .
                        implode(
                            ', ',
                            $duplicateMobiles
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Final Validation Message
            |--------------------------------------------------------------------------
            */

            $validationMessage =
                ! empty($validationMessages)
                    ? implode(
                        ' | ',
                        $validationMessages
                    )
                    : 'HR import validation failed.';

            return $this->importValidationResponse(
                $errors
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Save
        |--------------------------------------------------------------------------
        */

        DB::beginTransaction();

        try {
            /*
            |--------------------------------------------------------------------------
            | Current Primary HR
            |--------------------------------------------------------------------------
            */

            $existingPrimary =
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->where(
                        'is_primary',
                        true
                    )
                    ->lockForUpdate()
                    ->first();

            /*
            |--------------------------------------------------------------------------
            | Explicit Primary From Excel
            |--------------------------------------------------------------------------
            */

            $primaryRowIndex = null;

            foreach (
                $preparedRows
                as $index => $preparedRow
            ) {
                if (
                    $preparedRow[
                        'is_primary'
                    ]
                ) {
                    $primaryRowIndex =
                        $index;

                    break;
                }
            }

            /*
            |--------------------------------------------------------------------------
            | No Existing Primary + No Primary In Excel
            |--------------------------------------------------------------------------
            |
            | First imported HR automatically becomes primary.
            |
            */

            if (
                ! $existingPrimary
                &&
                $primaryRowIndex === null
            ) {
                $preparedRows[0][
                    'is_primary'
                ] = true;

                $primaryRowIndex = 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Imported HR Selected As Primary
            |--------------------------------------------------------------------------
            |
            | Existing primary becomes non-primary.
            |
            */

            if (
                $primaryRowIndex !== null
            ) {
                AtsCompanyHrContact::query()
                    ->where(
                        'company_id',
                        $companyId
                    )
                    ->update([
                        'is_primary' =>
                            false,
                    ]);
            }

            $imported = [];

            foreach (
                $preparedRows
                as $row
            ) {
                /*
                |--------------------------------------------------------------------------
                | Create / Update HR By Company + Work Email
                |--------------------------------------------------------------------------
                |
                | If the same HR email already exists in this company, update that HR
                | instead of creating a duplicate record. For a new email, keep the
                | existing create flow.
                |
                */

                $hr =
                    ! empty($row['existing_hr_id'])
                        ? AtsCompanyHrContact::query()
                            ->where(
                                'id',
                                $row['existing_hr_id']
                            )
                            ->where(
                                'company_id',
                                $companyId
                            )
                            ->lockForUpdate()
                            ->first()
                        : new AtsCompanyHrContact();

                if (! $hr) {
                    throw new \RuntimeException(
                        'Existing HR contact could not be found for update.'
                    );
                }

                $isExistingHr =
                    $hr->exists;

                $auditBeforeImport =
                    $isExistingHr
                        ? $this->buildHrAuditSnapshot(
                            (int) $hr->id
                        )
                        : null;

                if (! $isExistingHr) {
                    $hr->company_id =
                        $companyId;

                    $hr->created_by =
                        $request->user()?->id
                        ?? auth()->id();
                } else {
                    $hr->updated_by =
                        $request->user()?->id
                        ?? auth()->id();
                }

                $hr->full_name =
                    $row['full_name'];

                $hr->work_email =
                    $row['work_email'];

                $hr->designation =
                    $row['designation'];

                /*
                 * Every imported HR is active.
                 */
                $hr->status =
                    'active';

                /*
                 * Keep the existing primary HR unchanged when the import file does
                 * not explicitly select a primary HR. Existing primary-management
                 * behavior remains unchanged when an imported row has is_primary=yes.
                 */
                if (
                    $primaryRowIndex !== null
                    ||
                    ! $isExistingHr
                ) {
                    $hr->is_primary =
                        $row['is_primary'];
                }

                $hr->hiring_updates =
                    $row['hiring_updates'];

                $hr->interview_coordination =
                    $row['interview_coordination'];

                $hr->offer_communication =
                    $row['offer_communication'];

                $hr->comment =
                    $row['comment'];

                $hr->save();

                /*
                |--------------------------------------------------------------------------
                | Replace Existing Mobiles / Locations On Re-Import
                |--------------------------------------------------------------------------
                |
                | Re-imported HR details must reflect the latest Excel row completely.
                |
                */

                AtsCompanyHrMobile::query()
                    ->where(
                        'hr_contact_id',
                        $hr->id
                    )
                    ->delete();

                AtsCompanyHrLocation::query()
                    ->where(
                        'hr_contact_id',
                        $hr->id
                    )
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | Mobiles
                |--------------------------------------------------------------------------
                */

                foreach (
                    $row['mobile_numbers']
                    as $mobileIndex =>
                        $mobileNumber
                ) {
                    AtsCompanyHrMobile::create([
                        'hr_contact_id' =>
                            $hr->id,

                        'country_code' =>
                            '+91',

                        'mobile_number' =>
                            $mobileNumber,

                        'is_primary' =>
                            $mobileIndex === 0,

                        'sort_order' =>
                            $mobileIndex + 1,
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Hiring Locations
                |--------------------------------------------------------------------------
                */

                foreach (
                    $row['hiring_locations']
                    as $locationIndex =>
                        $location
                ) {
                    AtsCompanyHrLocation::create([
                        'hr_contact_id' =>
                            $hr->id,

                        'hiring_scope' =>
                            $location[
                                'hiring_scope'
                            ],

                        'city' =>
                            $location[
                                'city'
                            ],

                        'state' =>
                            $location[
                                'state'
                            ],

                        'area' =>
                            $location[
                                'area'
                            ],

                        'sort_order' =>
                            $locationIndex + 1,
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Internal Recruiters
                |--------------------------------------------------------------------------
                */

                $hr
                    ->internalRecruiters()
                    ->sync(
                        $row[
                            'internal_recruiter_ids'
                        ]
                    );

                /*
                |--------------------------------------------------------------------------
                | Imported Comment History
                |--------------------------------------------------------------------------
                */

                if (
                    $row['comment'] !== null
                ) {
                    AtsCompanyHrComment::create([
                        'hr_contact_id' =>
                            $hr->id,

                        'commented_by' =>
                            $request->user()?->id
                            ?? auth()->id(),

                        'comment' =>
                            $row['comment'],
                    ]);
                }

                $auditAfterImport =
                    $this->buildHrAuditSnapshot(
                        (int) $hr->id
                    );

                if (! $isExistingHr) {
                    AuditLogService::log(
                        module: 'company_hr_contacts',
                        entityType: 'company_hr_contact',
                        entityId: $hr->id,
                        action: 'created',
                        actor: $request->user(),
                        data: [
                            'hr_contact' => [
                                'id' => $hr->id,
                                'company_id' => (int) $companyId,
                                'full_name' => $hr->full_name,
                                'work_email' => $hr->work_email,
                                'created_by' => $hr->created_by,
                                'created_via' => 'import',
                            ],
                            'snapshot' => $auditAfterImport,
                        ],
                        organizationId: $request->user()?->organization_id ?? 1
                    );
                } else {
                    $auditChangedFields =
                        $this->buildHrAuditChangedFields(
                            $auditBeforeImport ?? [],
                            $auditAfterImport ?? []
                        );

                    if (! empty($auditChangedFields)) {
                        AuditLogService::log(
                            module: 'company_hr_contacts',
                            entityType: 'company_hr_contact',
                            entityId: $hr->id,
                            action: 'updated',
                            actor: $request->user(),
                            data: [
                                'hr_contact' => [
                                    'id' => $hr->id,
                                    'company_id' => (int) $companyId,
                                    'full_name' => $hr->full_name,
                                    'work_email' => $hr->work_email,
                                    'created_by' => $hr->created_by,
                                    'edited_on_behalf_of' =>
                                        $request->user()
                                        &&
                                        ! empty($hr->created_by)
                                        &&
                                        (int) $request->user()->id !==
                                        (int) $hr->created_by,
                                    'updated_via' => 'import',
                                ],
                                'changed_fields' => $auditChangedFields,
                            ],
                            organizationId: $request->user()?->organization_id ?? 1
                        );
                    }
                }

                $imported[] = [
                    'id' =>
                        $hr->id,

                    'full_name' =>
                        $hr->full_name,

                    'work_email' =>
                        $hr->work_email,

                    'status' =>
                        $hr->status,

                    'is_primary' =>
                        (bool)
                        $hr->is_primary,

                    'internal_recruiter_emails' =>
                        $row[
                            'internal_recruiter_emails'
                        ],

                    'internal_recruiter_ids' =>
                        $row[
                            'internal_recruiter_ids'
                        ],
                ];
            }

            DB::commit();

            $companyNotificationUserIds =
                $this->companyNotificationUserIds(
                    (int) $companyId,
                    $request->user()?->id
                );

            if (
                ! empty($companyNotificationUserIds)
                &&
                count($imported) > 0
            ) {
                AtsNotificationService::sendToUsers(
                    userIds:
                        $companyNotificationUserIds,

                    module:
                        'companies',

                    process:
                        'company_hr_imported',

                    type:
                        'company_hr_imported',

                    title:
                        'Company HR Contacts Imported',

                    message:
                        count($imported) .
                        ' HR contact(s) have been imported for company "' .
                        $company->company_name .
                        '".',

                    entityType:
                        'company',

                    entityId:
                        (int) $companyId,

                    data: [
                        'company_id' =>
                            (int) $companyId,

                        'company_name' =>
                            $company->company_name,

                        'total_imported' =>
                            count($imported),
                    ],

                    redirectData: [
                        'module' =>
                            'companies',

                        'screen' =>
                            'company_preview',

                        'company_id' =>
                            (int) $companyId,

                        'tab' =>
                            'hr_contacts',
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
                    'HR contacts imported successfully.',
                    [
                        'company_id' =>
                            (int) $companyId,

                        'company_name' =>
                            $company->company_name,

                        'total_imported' =>
                            count($imported),

                        'imported' =>
                            $imported,
                    ]
                ),
                200
            );

        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

    } catch (\Illuminate\Database\QueryException $e) {

        $databaseErrorMessage =
            strtolower(
                $e->getMessage()
            );

        /*
        |--------------------------------------------------------------------------
        | Duplicate HR Work Email
        |--------------------------------------------------------------------------
        |
        | Business validation error.
        | Do NOT log.
        |--------------------------------------------------------------------------
        */

        if (
            (string) $e->getCode() ===
            '23000'
            &&
            str_contains(
                $databaseErrorMessage,
                'duplicate entry'
            )
            &&
            (
                str_contains(
                    $databaseErrorMessage,
                    'work_email'
                )
                ||
                str_contains(
                    $databaseErrorMessage,
                    'ats_company_hr_contacts_work_email'
                )
            )
        ) {
            $duplicateEmail =
                null;

            if (
                preg_match(
                    "/Duplicate entry '([^']+)'/i",
                    $e->getMessage(),
                    $matches
                )
            ) {
                $duplicateEmail =
                    $matches[1]
                    ?? null;
            }

            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'work_email',
                    'message' => $duplicateEmail
                        ? 'HR contact already exists in this company with email: ' . $duplicateEmail
                        : 'HR contact with this work email already exists in this company.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Duplicate HR Mobile Number
        |--------------------------------------------------------------------------
        |
        | Business validation error.
        | Do NOT log.
        |--------------------------------------------------------------------------
        */

        if (
            (string) $e->getCode() ===
            '23000'
            &&
            str_contains(
                $databaseErrorMessage,
                'duplicate entry'
            )
            &&
            (
                str_contains(
                    $databaseErrorMessage,
                    'ats_company_hr_mobile_unique'
                )
                ||
                str_contains(
                    $databaseErrorMessage,
                    'ats_company_hr_mobiles'
                )
            )
        ) {
            $duplicateMobile =
                null;

            if (
                preg_match(
                    "/Duplicate entry '([^']+)'/i",
                    $e->getMessage(),
                    $matches
                )
            ) {
                $duplicateMobile =
                    $matches[1]
                    ?? null;
            }

            $displayMobile =
                $duplicateMobile
                    ? str_replace(
                        '-',
                        ' ',
                        $duplicateMobile
                    )
                    : null;

            return $this->importValidationResponse([
                [
                    'row' => null,
                    'field' => 'mobile_numbers',
                    'message' => $displayMobile
                        ? 'HR mobile number already exists: ' . $displayMobile
                        : 'HR mobile number already exists.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Other Database Errors
        |--------------------------------------------------------------------------
        */

        Log::error(
            'Company HR import database error: ' .
            $e->getMessage(),
            [
                'company_id' =>
                    $companyId,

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

    } catch (\Throwable $e) {

        /*
        |--------------------------------------------------------------------------
        | Unexpected Errors
        |--------------------------------------------------------------------------
        */

        Log::error(
            'Company HR import error: ' .
            $e->getMessage(),
            [
                'company_id' =>
                    $companyId,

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

private function importValidationResponse(
    array $errors
) {
    return response()->json(
        data_res(
            422,
            'HR import validation failed.',
            [
                'errors' => array_values($errors),
            ]
        ),
        422
    );
}

private function importBoolean(
    $value
): bool {
    $value = strtolower(
        trim(
            (string) $value
        )
    );

    /*
    |--------------------------------------------------------------------------
    | HR Import Boolean Rule
    |--------------------------------------------------------------------------
    |
    | Only explicit YES values are stored as true.
    | Everything else, including blank or any unexpected value, is stored as false.
    |
    | YES values:
    | yes, true, 1, y
    |
    | NO values:
    | no, false, 0, n, blank, or any other text/value
    |--------------------------------------------------------------------------
    */

    return in_array(
        $value,
        [
            'yes',
            'true',
            '1',
            'y',
        ],
        true
    );
}
private function parseImportMobiles(
    $value
): array {
    return collect(
        explode(
            '|',
            (string) $value
        )
    )
        ->map(
            function ($number) {
                $number =
                    preg_replace(
                        '/\D+/',
                        '',
                        (string) $number
                    );

                return trim(
                    $number
                );
            }
        )
        ->filter(
            fn ($number) =>
                preg_match(
                    '/^[0-9]{10}$/',
                    $number
                )
        )
        ->unique()
        ->values()
        ->all();
}
private function parseImportLocations(
    string $hiringScope,
    $locationValue,
    $areaValue
): array {
    /*
    |--------------------------------------------------------------------------
    | Specific Hiring Scope
    |--------------------------------------------------------------------------
    |
    | Existing City:State format stays unchanged.
    | Example: Delhi:Delhi|Noida:Uttar Pradesh
    |
    */
    if ($hiringScope === 'specific') {
        return collect(
            explode(
                '|',
                (string) $locationValue
            )
        )
            ->map(
                function ($location) {
                    $parts = explode(
                        ':',
                        (string) $location,
                        2
                    );

                    $city = trim(
                        $parts[0] ?? ''
                    );

                    $state = trim(
                        $parts[1] ?? ''
                    );

                    if (
                        $city === ''
                        ||
                        $state === ''
                    ) {
                        return null;
                    }

                    return [
                        'hiring_scope' =>
                            'specific',

                        'city' =>
                            $city,

                        'state' =>
                            $state,

                        'area' =>
                            null,
                    ];
                }
            )
            ->filter()
            ->unique(
                fn ($location) =>
                    strtolower(
                        ($location['city'] ?? '') .
                        '|' .
                        ($location['state'] ?? '')
                    )
            )
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Pan India Hiring Scope
    |--------------------------------------------------------------------------
    |
    | hiring_locations is intentionally ignored.
    | Only values from the area column are used.
    |
    */
    if ($hiringScope === 'pan_india') {
        return collect(
            explode(
                '|',
                (string) $areaValue
            )
        )
            ->map(
                function ($areaValue) {
                    $area = $this->normalizeHiringArea(
                        $areaValue
                    );

                    if ($area === null) {
                        return null;
                    }

                    return [
                        'hiring_scope' =>
                            'pan_india',

                        'city' =>
                            null,

                        'state' =>
                            null,

                        'area' =>
                            $area,
                    ];
                }
            )
            ->filter()
            ->unique(
                fn ($location) =>
                    strtolower(
                        (string) ($location['area'] ?? '')
                    )
            )
            ->values()
            ->all();
    }

    return [];
}

private function normalizeHiringArea(
    $value
): ?string {
    $normalized = strtolower(
        trim(
            (string) $value
        )
    );

    $areas = [
        'entire east' => 'Entire East',
        'entire north' => 'Entire North',
        'entire south' => 'Entire South',
        'entire west' => 'Entire West',
        'pan india' => 'Pan India',
        'rest of east' => 'Rest of East',
        'rest east' => 'Rest of East',
        'rest of west' => 'Rest of West',
        'rest west' => 'Rest of West',
        'rest of north' => 'Rest of North',
        'rest north' => 'Rest of North',
        'rest of south' => 'Rest of South',
        'rest south' => 'Rest of South',
    ];

    return $areas[$normalized]
        ?? null;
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