<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Designation;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DesignationController extends Controller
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
        $designations = Designation::where('company_id', $this->companyId())
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->boolean('status'));
            })
            ->latest()
            ->paginate(15);

        return response()->json($designations);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('designations', 'name')
                    ->where('company_id', $companyId),
            ],
            'code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('designations', 'code')
                    ->where('company_id', $companyId),
            ],
            'description' => ['nullable', 'string'],
        ]);

        $designation = DB::transaction(function () use ($validated, $companyId) {

            $designation = Designation::create([
                ...$validated,
                'company_id' => $companyId,
                'status' => true,
            ]);

            $this->audit->log(
                $designation,
                'created',
                null,
                $designation->toArray(),
                'Designation created.',
                [],
                auth()->user(),
                $companyId,
                null
            );

            return $designation;
        });

        return response()->json([
            'message' => 'Designation created successfully.',
            'data' => $designation,
        ], 201);
    }

    public function show($id)
    {
        $designation = Designation::where('company_id', $this->companyId())
            ->findOrFail($id);

        return response()->json($designation);
    }

    public function update(Request $request, $id)
    {
        $companyId = $this->companyId();

        $designation = Designation::where('company_id', $companyId)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('designations', 'name')
                    ->where('company_id', $companyId)
                    ->ignore($designation->id),
            ],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:30',
                Rule::unique('designations', 'code')
                    ->where('company_id', $companyId)
                    ->ignore($designation->id),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $designation = DB::transaction(function () use (
            $designation,
            $validated,
            $companyId
        ) {
            $oldValues = $designation->only([
                'name',
                'code',
                'description',
            ]);

            $designation->update($validated);

            $newValues = $designation->only([
                'name',
                'code',
                'description',
            ]);

            $this->audit->log(
                $designation,
                'updated',
                $oldValues,
                $newValues,
                'Designation updated.',
                [],
                auth()->user(),
                $companyId,
                null
            );

            return $designation->fresh();
        });

        return response()->json([
            'message' => 'Designation updated successfully.',
            'data' => $designation,
        ]);
    }

    public function activate($id)
    {
        $companyId = $this->companyId();

        $designation = Designation::where('company_id', $companyId)
            ->where('status', false)
            ->findOrFail($id);

        DB::transaction(function () use ($designation, $companyId) {

            $oldValues = ['status' => $designation->status];

            $designation->update(['status' => true]);

            $this->audit->log(
                $designation,
                'activated',
                $oldValues,
                ['status' => $designation->status],
                'Designation activated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Designation activated successfully.',
        ]);
    }

    public function deactivate($id)
    {
        $companyId = $this->companyId();

        $designation = Designation::where('company_id', $companyId)
            ->where('status', true)
            ->findOrFail($id);

        DB::transaction(function () use ($designation, $companyId) {

            $oldValues = ['status' => $designation->status];

            $designation->update(['status' => false]);

            $this->audit->log(
                $designation,
                'deactivated',
                $oldValues,
                ['status' => $designation->status],
                'Designation deactivated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Designation deactivated successfully.',
        ]);
    }
}
