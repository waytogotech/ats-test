<?php

namespace App\Http\Controllers\Api;

use App\Models\Department;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Services\AuditLogService;

class DepartmentController extends Controller
{
  public function index(Request $request)
{
    abort_unless($request->user()->can('departments.view'), 403);
    
    $departments = Department::query()

        // Search filter
        ->when($request->search, function ($query, $search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        })

        // Status filter
        ->when($request->status, function ($query, $status) {
            $query->where('status', $status);
        })
            // Name filter
        ->when($request->name, function ($query, $name) {
            $query->where('name', 'like', "%{$name}%");
        })

        // Code filter
        ->when($request->code, function ($query, $code) {
            $query->where('code', 'like', "%{$code}%");
        })

        // Sort filter
        ->when($request->sort, function ($query, $sort) {

            if ($sort == 'a_to_z') {
                $query->orderBy('name', 'asc');
            }

            if ($sort == 'z_to_a') {
                $query->orderBy('name', 'desc');
            }

            if ($sort == 'old_to_new') {
                $query->orderBy('created_at', 'asc');
            }

            if ($sort == 'new_to_old') {
                $query->orderBy('created_at', 'desc');
            }
        }, function ($query) {
            $query->latest();
        })

        ->paginate($request->get('per_page', 10));

    return response()->json($departments);
}

    public function store(StoreDepartmentRequest $request)
    {
        $department = Department::create($request->validated());

        AuditLogService::log(
            module: 'departments',
            entityType: 'department',
            entityId: $department->id,
            action: 'created',
            actor: $request->user(),
            data: [
                'department' => [
                    'id' => $department->id,
                    'name' => $department->name,
                    'code' => $department->code,
                    'status' => $department->status,
                ],
            ],
            organizationId: $request->user()->organization_id ?? 1
        );

        return response()->json([
            'message' => 'Department created successfully.',
            'department' => $department,
        ], 201);
    }

    public function show(Request $request, Department $department)
    {
        abort_unless($request->user()->can('departments.view'), 403);

        $auditLog = null;

        if (
            $request->user()->hasRole(
                'super-admin'
            )
        ) {
            $auditLog =
                AuditLogService::getEntityLog(
                    organizationId:
                        $request->user()->organization_id
                        ?? 1,

                    module:
                        'departments',

                    entityType:
                        'department',

                    entityId:
                        $department->id
                );
        }

        return response()->json([
            'department' => $department,
            'audit_log' => $auditLog,
        ]);
    }

    public function update(UpdateDepartmentRequest $request, Department $department)
    {
        $validated = $request->validated();

        $auditOldState = [];

        foreach ($validated as $field => $value) {
            $auditOldState[$field] = $department->{$field};
        }

        $department->update($validated);

        $auditFreshDepartment = $department->fresh();

        $changedFields = [];

        foreach ($validated as $field => $value) {
            $oldValue = $auditOldState[$field] ?? null;
            $newValue = $auditFreshDepartment->{$field};

            if ($oldValue !== $newValue) {
                $changedFields[$field] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        if (! empty($changedFields)) {
            AuditLogService::log(
                module: 'departments',
                entityType: 'department',
                entityId: $auditFreshDepartment->id,
                action: 'updated',
                actor: $request->user(),
                data: [
                    'department' => [
                        'id' => $auditFreshDepartment->id,
                        'name' => $auditFreshDepartment->name,
                        'code' => $auditFreshDepartment->code,
                        'status' => $auditFreshDepartment->status,
                    ],
                    'changed_fields' => $changedFields,
                ],
                organizationId: $request->user()->organization_id ?? 1
            );
        }

        return response()->json([
            'message' => 'Department updated successfully.',
            'department' => $department->fresh(),
        ]);
    }

    public function destroy(Request $request, Department $department)
    {
        abort_unless($request->user()->can('departments.delete'), 403);

        $auditDeletedDepartment = [
            'id' => $department->id,
            'name' => $department->name,
            'code' => $department->code,
            'status' => $department->status,
        ];

        $department->delete();

        AuditLogService::log(
            module: 'departments',
            entityType: 'department',
            entityId: $auditDeletedDepartment['id'],
            action: 'deleted',
            actor: $request->user(),
            data: [
                'department' => $auditDeletedDepartment,
            ],
            organizationId: $request->user()->organization_id ?? 1
        );

        return response()->json([
            'message' => 'Department deleted successfully.',
        ]);
    }
}
