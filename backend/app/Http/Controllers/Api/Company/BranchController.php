<?php

namespace App\Http\Controllers\Api\Company;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    /*
    |--------------------------------------------------------------------------
    | Index
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $query = Branch::where('company_id', $companyId);

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $branches = $query
            ->orderByDesc('is_main_branch')
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $branches,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Store
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],

            'code' => [
                'required',
                'string',
                'max:255',
                Rule::unique('branches', 'code')
                    ->where('company_id', $companyId),
            ],

            'address' => ['nullable', 'string'],
            'phone' => ['nullable', 'string', 'max:255'],

            'is_main_branch' => ['sometimes', 'boolean'],

            'status' => [
                'sometimes',
                Rule::in(['active', 'inactive']),
            ],
        ]);

        $newBranch = DB::transaction(function () use (
            $validated,
            $companyId
        ) {
            Company::whereKey($companyId)
                ->lockForUpdate()
                ->firstOrFail();

            $hasMainBranch = Branch::where('company_id', $companyId)
                ->where('is_main_branch', true)
                ->exists();

            $makeMain = !$hasMainBranch ||
                ($validated['is_main_branch'] ?? false);

            if ($makeMain) {
                Branch::where('company_id', $companyId)
                    ->update(['is_main_branch' => false]);
            }

            return Branch::create([
                'company_id' => $companyId,
                'name' => $validated['name'],
                'code' => $validated['code'],
                'address' => $validated['address'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'is_main_branch' => $makeMain,
                'status' => $validated['status'] ?? 'active',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Branch created successfully.',
            'data' => $newBranch,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | Show
    |--------------------------------------------------------------------------
    */

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $record = Branch::where('company_id', $branch->company_id)
            ->withCount([
                'users',
                'warehouses',
                'purchaseOrders',
                'salesOrders',
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $record,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, string $id)
    {
        $currentBranch = $this->currentBranch($request);
        $companyId = $currentBranch->company_id;

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:255'],

            'is_main_branch' => ['sometimes', 'boolean'],

            'status' => [
                'sometimes',
                Rule::in(['active', 'inactive']),
            ],
        ]);

        $record = DB::transaction(function () use (
            $validated,
            $companyId,
            $id
        ) {
            Company::whereKey($companyId)
                ->lockForUpdate()
                ->firstOrFail();

            $branch = Branch::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                $branch->is_main_branch &&
                ($validated['status'] ?? null) === 'inactive'
            ) {
                abort(422, 'Main branch cannot be deactivated.');
            }

            if (
                isset($validated['is_main_branch']) &&
                $validated['is_main_branch']
            ) {
                if ($branch->status !== 'active' &&
                    ($validated['status'] ?? null) !== 'active') {
                    abort(422, 'Inactive branch cannot be set as main branch.');
                }

                Branch::where('company_id', $companyId)
                    ->where('id', '!=', $branch->id)
                    ->update(['is_main_branch' => false]);
            }

            $branch->fill(
                collect($validated)
                    ->except('is_main_branch')
                    ->toArray()
            );

            if (isset($validated['is_main_branch'])) {
                $branch->is_main_branch = $validated['is_main_branch'];
            }

            $branch->save();

            return $branch;
        });

        return response()->json([
            'success' => true,
            'message' => 'Branch updated successfully.',
            'data' => $record->fresh(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Toggle Status
    |--------------------------------------------------------------------------
    */

    public function toggleStatus(Request $request, string $id)
    {
        $currentBranch = $this->currentBranch($request);

        $record = Branch::where('company_id', $currentBranch->company_id)
            ->findOrFail($id);

        if ($record->is_main_branch) {
            abort(422, 'Main branch status cannot be changed.');
        }

        $record->status = $record->status === 'active'
            ? 'inactive'
            : 'active';

        $record->save();

        return response()->json([
            'success' => true,
            'message' => 'Branch status updated successfully.',
            'data' => $record,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Set Main Branch
    |--------------------------------------------------------------------------
    */

    public function setMainBranch(Request $request, string $id)
    {
        $currentBranch = $this->currentBranch($request);
        $companyId = $currentBranch->company_id;

        $record = DB::transaction(function () use ($companyId, $id) {

            Company::whereKey($companyId)
                ->lockForUpdate()
                ->firstOrFail();

            $branch = Branch::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($branch->status !== 'active') {
                abort(422, 'Inactive branch cannot be set as main branch.');
            }

            Branch::where('company_id', $companyId)
                ->update(['is_main_branch' => false]);

            $branch->is_main_branch = true;
            $branch->save();

            return $branch;
        });

        return response()->json([
            'success' => true,
            'message' => 'Main branch updated successfully.',
            'data' => $record,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Destroy
    |--------------------------------------------------------------------------
    */

    public function destroy(Request $request, string $id)
    {
        $currentBranch = $this->currentBranch($request);
        $companyId = $currentBranch->company_id;

        DB::transaction(function () use ($companyId, $id) {

            Company::whereKey($companyId)
                ->lockForUpdate()
                ->firstOrFail();

            $branch = Branch::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($branch->is_main_branch) {
                abort(422, 'Main branch cannot be deleted.');
            }

            $hasRecords =
                $branch->users()->exists() ||
                $branch->warehouses()->exists() ||
                $branch->purchaseRequests()->exists() ||
                $branch->purchaseOrders()->exists() ||
                $branch->supplierInvoices()->exists() ||
                $branch->quotations()->exists() ||
                $branch->salesOrders()->exists() ||
                $branch->salesInvoices()->exists() ||
                $branch->cashBankAccounts()->exists() ||
                $branch->customerPayments()->exists() ||
                $branch->supplierPayments()->exists() ||
                $branch->expenses()->exists() ||
                $branch->cashBankTransactions()->exists() ||
                $branch->journalEntries()->exists() ||
                $branch->employeeHistories()->exists();

            if ($hasRecords) {
                abort(
                    422,
                    'Branch cannot be deleted because it has associated records.'
                );
            }

            $branch->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Branch deleted successfully.',
        ]);
    }
}
