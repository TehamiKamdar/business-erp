<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function __construct(
        private AuditService $audit
    ) {}

    private function companyId()
    {
        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique()
            ->values();

        abort_if($companyIds->count() !== 1, 403, 'Company context not found.');

        return $companyIds->first();
    }

    public function index(Request $request)
    {
        $departments = Department::where('company_id', $this->companyId())
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->boolean('status'));
            })
            ->latest()
            ->paginate(15);

        return response()->json($departments);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('departments', 'name')
                    ->where('company_id', $companyId),
            ],
            'code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('departments', 'code')
                    ->where('company_id', $companyId),
            ],
            'description' => ['nullable', 'string'],
        ]);

        $department = DB::transaction(function () use ($validated, $companyId) {

            $department = Department::create([
                ...$validated,
                'company_id' => $companyId,
                'status' => true,
            ]);

            $this->audit->log(
                $department,
                'created',
                null,
                $department->toArray(),
                'Department created.',
                [],
                auth()->user(),
                $companyId,
                null
            );

            return $department;
        });

        return response()->json([
            'message' => 'Department created successfully.',
            'data' => $department,
        ], 201);
    }

    public function show($id)
    {
        $department = Department::where('company_id', $this->companyId())
            ->findOrFail($id);

        return response()->json($department);
    }

    public function update(Request $request, $id)
    {
        $companyId = $this->companyId();

        $department = Department::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('departments', 'name')
                    ->where('company_id', $companyId)
                    ->ignore($department->id),
            ],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:30',
                Rule::unique('departments', 'code')
                    ->where('company_id', $companyId)
                    ->ignore($department->id),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $department = DB::transaction(function () use (
            $department,
            $validated,
            $companyId
        ) {
            $oldValues = $department->only([
                'name',
                'code',
                'description',
            ]);

            $department->update($validated);

            $newValues = $department->only([
                'name',
                'code',
                'description',
            ]);

            $this->audit->log(
                $department,
                'updated',
                $oldValues,
                $newValues,
                'Department updated.',
                [],
                auth()->user(),
                $companyId,
                null
            );

            return $department->fresh();
        });

        return response()->json([
            'message' => 'Department updated successfully.',
            'data' => $department,
        ]);
    }

    public function activate($id)
    {
        $companyId = $this->companyId();

        $department = Department::where('company_id', $companyId)
            ->where('status', false)
            ->findOrFail($id);

        DB::transaction(function () use ($department, $companyId) {

            $oldValues = ['status' => $department->status];

            $department->update(['status' => true]);

            $this->audit->log(
                $department,
                'activated',
                $oldValues,
                ['status' => $department->status],
                'Department activated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Department activated successfully.',
        ]);
    }

    public function deactivate($id)
    {
        $companyId = $this->companyId();

        $department = Department::where('company_id', $companyId)
            ->where('status', true)
            ->findOrFail($id);

        DB::transaction(function () use ($department, $companyId) {

            $oldValues = ['status' => $department->status];

            $department->update(['status' => false]);

            $this->audit->log(
                $department,
                'deactivated',
                $oldValues,
                ['status' => $department->status],
                'Department deactivated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Department deactivated successfully.',
        ]);
    }
}
