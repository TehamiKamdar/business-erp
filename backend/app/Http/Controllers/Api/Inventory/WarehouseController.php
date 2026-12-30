<?php

namespace App\Http\Controllers\Api\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WarehouseController extends Controller
{
    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function generateWarehouseCode(string $branchId): string
    {
        $branch = Branch::findOrFail($branchId);

        $prefix = "WRH-{$branch->code}-";

        $lastCode = Warehouse::query()
            ->where('branch_id', $branchId)
            ->where('code', 'like', $prefix . '%')
            ->orderByDesc('code')
            ->value('code');

        $lastSequence = $lastCode
            ? (int) substr($lastCode, strlen($prefix))
            : 0;

        return $prefix . str_pad(
            $lastSequence + 1,
            4,
            '0',
            STR_PAD_LEFT
        );
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);

        $query = Warehouse::where('branch_id', $branch->id);

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $warehouses = $query
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $warehouses,
        ]);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $warehouse = DB::transaction(function () use ($validated, $branch) {

            DB::table('branches')
                ->where('id', $branch->id)
                ->lockForUpdate()
                ->first();

            $code = $this->generateWarehouseCode($branch->id);

            return Warehouse::create([
                ...$validated,
                'code' => $code,
                'branch_id' => $branch->id,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Warehouse created successfully.',
            'data' => $warehouse,
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $warehouse = Warehouse::where('branch_id', $branch->id)
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $warehouse,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $warehouse = Warehouse::where('branch_id', $branch->id)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('warehouses', 'code')
                    ->where('branch_id', $branch->id)
                    ->ignore($warehouse->id),
            ],
            'address' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $warehouse->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Warehouse updated successfully.',
            'data' => $warehouse->fresh(),
        ]);
    }

    public function destroy(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $warehouse = Warehouse::where('branch_id', $branch->id)
            ->findOrFail($id);

        $warehouse->update([
            'status' => 'inactive',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Warehouse deactivated successfully.',
        ]);
    }
}
