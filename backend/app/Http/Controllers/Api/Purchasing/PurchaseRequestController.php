<?php

namespace App\Http\Controllers\Api\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PurchaseRequestController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function validateItems(array $items, string $companyId)
    {
        foreach ($items as $item) {
            $product = Product::where('company_id', $companyId)
                ->where('status', 'active')
                ->findOrFail($item['product_id']);

            $unit = Unit::where('status', 'active')
                ->findOrFail($item['unit_id']);

            $validUnit = DB::table('product_units')
                ->where('product_id', $product->id)
                ->where('unit_id', $unit->id)
                ->where('is_purchase_unit', true)
                ->where('status', 'active')
                ->exists();

            if (!$validUnit) {
                abort(
                    422,
                    "Selected unit is not an active purchase unit for product: {$product->name}"
                );
            }
        }
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $query = PurchaseRequest::with([
            'branch',
            'warehouse',
            'requester',
            'approver',
            'items.product',
            'items.unit',
        ])
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            });

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where('request_number', 'like', "%{$search}%");
        }

        return response()->json([
            'data' => $query->latest()->paginate(15),
        ]);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'uuid', 'exists:warehouses,id'],

            'request_number' => [
                'required',
                'string',
                'max:255',
            ],

            'required_date' => ['nullable', 'date', 'after_or_equal:request_date'],

            'priority' => [
                'required',
                Rule::in(['low', 'normal', 'high', 'urgent']),
            ],

            'notes' => ['nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid', 'exists:products,id'],
            'items.*.unit_id' => ['required', 'uuid', 'exists:units,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        // Warehouse active branch validation
        if (!empty($validated['warehouse_id'])) {
            Warehouse::query()
                ->where('branch_id', $branch->id)
                ->findOrFail($validated['warehouse_id']);
        }

        // Validate products and purchase units against company
        $this->validateItems($validated['items'], $companyId);

        // Request number uniqueness within active branch
        $requestExists = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->where('request_number', $validated['request_number'])
            ->exists();

        if ($requestExists) {
            throw ValidationException::withMessages([
                'request_number' => 'This request number already exists in this branch.',
            ]);
        }

        $purchaseRequest = DB::transaction(function () use (
            $validated,
            $branch
        ) {
            $purchaseRequest = PurchaseRequest::create([
                'branch_id' => $branch->id,
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'request_number' => $validated['request_number'],
                'request_date' => $validated['request_date'] ?? now(),
                'required_date' => $validated['required_date'] ?? null,
                'priority' => $validated['priority'],
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'requested_by' => auth()->id(),
            ]);

            $purchaseRequest->items()->createMany($validated['items']);

            return $purchaseRequest;
        });

        $this->auditService->log(
            auditable: $purchaseRequest,
            action: 'created',
            newValues: $purchaseRequest->getAttributes(),
            description: 'Purchase request created successfully.',
            metadata: [
                'items_count' => count($validated['items']),
                'request_number' => $purchaseRequest->request_number,
                'priority' => $purchaseRequest->priority,
            ],
            companyId: $branch->company_id,
            branchId: $branch->id
        );

        return response()->json([
            'message' => 'Purchase request created successfully.',
            'data' => $purchaseRequest->load([
                'branch',
                'warehouse',
                'requester',
                'items.product',
                'items.unit',
            ]),
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::with([
            'branch',
            'warehouse',
            'requester',
            'approver',
            'items.product',
            'items.unit',
            'purchaseOrders',
        ])
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        return response()->json([
            'data' => $purchaseRequest,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseRequest->status !== 'draft') {
            return response()->json([
                'message' => 'Only draft purchase requests can be updated.',
            ], 422);
        }

        $validated = $request->validate([
            'warehouse_id' => ['sometimes', 'nullable', 'uuid', 'exists:warehouses,id'],

            'request_number' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('purchase_requests', 'request_number')
                    ->where('branch_id', $branch->id)
                    ->ignore($purchaseRequest->id),
            ],

            'request_date' => ['sometimes', 'required', 'date'],
            'required_date' => ['sometimes', 'nullable', 'date'],
            'priority' => [
                'sometimes',
                'required',
                Rule::in(['low', 'normal', 'high', 'urgent']),
            ],

            'notes' => ['nullable', 'string'],

            'items' => ['sometimes', 'required', 'array', 'min:1'],
            'items.*.product_id' => ['required_with:items', 'uuid', 'exists:products,id'],
            'items.*.unit_id' => ['required_with:items', 'uuid', 'exists:units,id'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        if (
            array_key_exists('warehouse_id', $validated) &&
            $validated['warehouse_id'] !== null
        ) {
            Warehouse::where('branch_id', $branch->id)
                ->findOrFail($validated['warehouse_id']);
        }

        if (isset($validated['items'])) {
            $this->validateItems($validated['items'], $companyId);
        }

        DB::transaction(function () use ($purchaseRequest, $validated, $branch) {
            $items = $validated['items'] ?? null;

            $purchaseRequest->update(
                collect($validated)->except('items')->toArray()
            );

            if ($items !== null) {
                $purchaseRequest->items()->delete();
                $purchaseRequest->items()->createMany($items);
            }
        });

        return response()->json([
            'message' => 'Purchase request updated successfully.',
            'data' => $purchaseRequest->fresh()->load([
                'branch',
                'warehouse',
                'requester',
                'items.product',
                'items.unit',
            ]),
        ]);
    }

    public function submit(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseRequest->status !== 'draft') {
            return response()->json([
                'message' => 'Only draft purchase requests can be submitted.',
            ], 422);
        }

        $purchaseRequest->update([
            'status' => 'pending',
        ]);

        return response()->json([
            'message' => 'Purchase request submitted successfully.',
            'data' => $purchaseRequest->fresh()->load(
                'items.product',
                'items.unit'
            ),
        ]);
    }

    public function approve(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseRequest->status !== 'pending') {
            return response()->json([
                'message' => 'Only pending purchase requests can be approved.',
            ], 422);
        }

        $purchaseRequest->update([
            'status' => 'approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        return response()->json([
            'message' => 'Purchase request approved successfully.',
            'data' => $purchaseRequest->fresh()->load([
                'requester',
                'approver',
                'items.product',
                'items.unit',
            ]),
        ]);
    }

    public function reject(Request $request, string $id)
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseRequest->status !== 'pending') {
            return response()->json([
                'message' => 'Only pending purchase requests can be rejected.',
            ], 422);
        }

        $purchaseRequest->update([
            'status' => 'rejected',
            'rejected_by' => auth()->id(),
            'rejected_at' => now(),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        return response()->json([
            'message' => 'Purchase request rejected successfully.',
            'data' => $purchaseRequest->fresh()->load([
                'requester',
                'rejecter',
                'items.product',
                'items.unit',
            ]),
        ]);
    }

    public function cancel(Request $request, string $id)
    {
        $validated = $request->validate([
            'cancellation_reason' => ['required', 'string', 'max:2000'],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseRequest = PurchaseRequest::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if (!in_array($purchaseRequest->status, ['draft', 'pending'])) {
            return response()->json([
                'message' => 'Only draft or pending purchase requests can be canceled.',
            ], 422);
        }

        $purchaseRequest->update([
            'status' => 'canceled',
            'canceled_by' => auth()->id(),
            'canceled_at' => now(),
            'cancellation_reason' => $validated['cancellation_reason'],
        ]);

        return response()->json([
            'message' => 'Purchase request canceled successfully.',
            'data' => $purchaseRequest->fresh()->load([
                'requester',
                'canceler',
                'items.product',
                'items.unit',
            ]),
        ]);
    }
}
