<?php

namespace App\Http\Controllers\Api\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Unit;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function getPurchaseUnitDetails($productId, $unitId)
    {
        return DB::table('product_units')
            ->where('product_id', $productId)
            ->where('unit_id', $unitId)
            ->where('is_purchase_unit', true)
            ->where('status', 'active')
            ->first();
    }

    private function validateItems(array $items, string $companyId)
    {
        foreach ($items as $item) {
            $product = Product::where('company_id', $companyId)
                ->where('status', 'active')
                ->findOrFail($item['product_id']);

            $unit = Unit::where('status', 'active')
                ->findOrFail($item['unit_id']);

            $unitDetails = $this->getPurchaseUnitDetails(
                $product->id,
                $unit->id
            );

            if (!$unitDetails) {
                abort(
                    422,
                    "Selected unit is not an active purchase unit for product: {$product->name}"
                );
            }
        }
    }

    private function generateOrderNumber(
        string $branchId,
        string $orderDate
    ): string {
        $year = Carbon::parse($orderDate)->format('Y');

        $prefix = "PO-{$year}-";

        $lastNumber = PurchaseOrder::query()
            ->where('branch_id', $branchId)
            ->where('order_number', 'like', $prefix . '%')
            ->orderByDesc('order_number')
            ->value('order_number');

        $lastSequence = $lastNumber
            ? (int) substr($lastNumber, strlen($prefix))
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
        $companyId = $branch->company_id;

        $query = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            })
            ->with([
                'supplier',
                'branch',
                'warehouse',
                'purchaseRequest',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.purchaseRequestItem',
            ])
            ->latest();

        // Supplier filter
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        // Status filter
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Search by PO number
        if ($request->filled('search')) {
            $search = $request->search;

            $query->where('order_number', 'like', "%{$search}%");
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate(15),
        ]);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'supplier_id' => [
                'required',
                'uuid',
                Rule::exists('suppliers', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'warehouse_id' => ['required', 'uuid'],

            'purchase_request_id' => [
                'nullable',
                'uuid',
                'exists:purchase_requests,id',
            ],
            'expected_date' => [
                'nullable',
                'date',
                'after_or_equal:today',
            ],

            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_request_item_id' => [
                'nullable',
                'uuid',
            ],
            'items.*.product_id' => ['required', 'uuid'],
            'items.*.unit_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        // Warehouse must belong to the active branch.
        $warehouseExists = DB::table('warehouses')
            ->where('id', $validated['warehouse_id'])
            ->where('branch_id', $branch->id)
            ->where('status', 'active')
            ->exists();

        if (!$warehouseExists) {
            abort(422, 'Selected warehouse does not belong to this branch.');
        }

        // Validate products and purchase units against the active company.
        $this->validateItems($validated['items'], $companyId);

        $purchaseOrder = DB::transaction(function () use (
            $validated,
            $branch,
            $companyId
        ) {
            // Lock branch to serialize PO numbering.
            DB::table('branches')
                ->where('id', $branch->id)
                ->lockForUpdate()
                ->first();

            $orderDate = now()->toDateString();

            $orderNumber = $this->generateOrderNumber(
                $branch->id,
                $orderDate
            );

            $purchaseRequest = null;

            if (!empty($validated['purchase_request_id'])) {
                $purchaseRequest = PurchaseRequest::query()
                    ->where('branch_id', $branch->id)
                    ->whereHas('branch', function ($query) use ($companyId) {
                        $query->where('company_id', $companyId);
                    })
                    ->lockForUpdate()
                    ->findOrFail($validated['purchase_request_id']);

                if ($purchaseRequest->status !== 'approved') {
                    abort(422, 'Only approved purchase requests can be converted.');
                }

                if (
                    $purchaseRequest->warehouse_id &&
                    $purchaseRequest->warehouse_id !== $validated['warehouse_id']
                ) {
                    abort(422, 'Purchase order warehouse must match the purchase request warehouse.');
                }
            }

            $preparedItems = [];

            $subtotal = 0;
            $totalDiscount = 0;
            $totalTax = 0;

            foreach ($validated['items'] as $item) {
                $unitDetails = $this->getPurchaseUnitDetails(
                    $item['product_id'],
                    $item['unit_id']
                );

                if (!$unitDetails) {
                    abort(422, 'Invalid purchase unit selected.');
                }

                $quantity = (float) $item['quantity'];
                $unitCost = (float) $item['unit_cost'];

                $conversionFactor = (float) $unitDetails->conversion_factor;

                if ($conversionFactor <= 0) {
                    abort(422, 'Invalid unit conversion factor.');
                }

                $baseQuantity = $quantity * $conversionFactor;

                $grossAmount = $quantity * $unitCost;

                $discount = (float) ($item['discount_amount'] ?? 0);
                $tax = (float) ($item['tax_amount'] ?? 0);

                if ($discount > $grossAmount) {
                    abort(422, 'Discount cannot exceed item gross amount.');
                }

                $itemTotal = $grossAmount - $discount + $tax;

                $subtotal += $grossAmount;
                $totalDiscount += $discount;
                $totalTax += $tax;

                $preparedItems[] = [
                    'product_id' => $item['product_id'],
                    'unit_id' => $item['unit_id'],
                    'quantity' => $quantity,
                    'conversion_factor' => $conversionFactor,
                    'base_quantity' => $baseQuantity,
                    'received_quantity' => 0,
                    'unit_cost' => $unitCost,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'total_amount' => $itemTotal,
                    'notes' => $item['notes'] ?? null,
                ];
            }

            if ($purchaseRequest) {
                $requestedItems = $purchaseRequest->items()
                    ->lockForUpdate()
                    ->get();

                $allocations = [];

                foreach ($preparedItems as $index => $preparedItem) {
                    $requestItemId = $validated['items'][$index]['purchase_request_item_id'] ?? null;

                    if (!$requestItemId) {
                        abort(422, 'Purchase request item reference is required.');
                    }

                    $requestItem = $requestedItems->firstWhere('id', $requestItemId);

                    if (!$requestItem) {
                        abort(422, 'Selected item does not belong to this purchase request.');
                    }

                    if ($requestItem->product_id !== $preparedItem['product_id']) {
                        abort(422, 'Purchase request product does not match.');
                    }

                    $requestedUnit = DB::table('product_units')
                        ->where('product_id', $requestItem->product_id)
                        ->where('unit_id', $requestItem->unit_id)
                        ->first();

                    if (!$requestedUnit || (float) $requestedUnit->conversion_factor <= 0) {
                        abort(422, 'Invalid purchase request unit conversion.');
                    }

                    $requestedBaseQuantity =
                        (float) $requestItem->quantity *
                        (float) $requestedUnit->conversion_factor;

                    $allocatedBaseQuantity = PurchaseOrder::where(
                        'purchase_request_id',
                        $purchaseRequest->id
                    )
                        ->whereHas('items', function ($query) use ($requestItemId) {
                            $query->where('purchase_request_item_id', $requestItemId);
                        })
                        ->with(['items' => function ($query) use ($requestItemId) {
                            $query->where('purchase_request_item_id', $requestItemId);
                        }])
                        ->get()
                        ->flatMap->items
                        ->sum('base_quantity');

                    $remainingBaseQuantity =
                        $requestedBaseQuantity - (float) $allocatedBaseQuantity;

                    if ($preparedItem['base_quantity'] > $remainingBaseQuantity) {
                        abort(422, 'Ordered quantity exceeds remaining purchase request quantity.');
                    }

                    $allocations[$index] = $requestItemId;
                }

                foreach ($preparedItems as $index => &$preparedItem) {
                    $preparedItem['purchase_request_item_id'] = $allocations[$index];
                }

                unset($preparedItem);
            }

            $order = PurchaseOrder::create([
                'supplier_id' => $validated['supplier_id'],
                'branch_id' => $branch->id,
                'warehouse_id' => $validated['warehouse_id'],
                'purchase_request_id' => $purchaseRequest?->id,

                'order_number' => $orderNumber,
                'order_date' => $orderDate,
                'expected_date' => $validated['expected_date'] ?? null,

                'status' => 'draft',
                'currency' => $validated['currency'] ?? 'PKR',

                'subtotal' => $subtotal,
                'discount_amount' => $totalDiscount,
                'tax_amount' => $totalTax,
                'total_amount' => $subtotal - $totalDiscount + $totalTax,

                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $order->items()->createMany($preparedItems);

            $this->auditService->log(
                auditable: $order,
                action: 'created',
                newValues: $order->getAttributes(),
                description: 'Purchase order created successfully.',
                metadata: [
                    'order_number' => $order->order_number,
                    'supplier_id' => $order->supplier_id,
                    'purchase_request_id' => $order->purchase_request_id,
                    'items_count' => count($preparedItems),
                    'total_amount' => $order->total_amount,
                ],
                companyId: $companyId,
                branchId: $branch->id
            );

            return $order;
        });

        return response()->json([
            'message' => 'Purchase order created successfully.',
            'data' => $purchaseOrder->load([
                'supplier',
                'branch',
                'warehouse',
                'purchaseRequest',
                'items.product',
                'items.unit',
            ]),
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseOrder = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            })
            ->with([
                'supplier.addresses',
                'branch',
                'warehouse',
                'purchaseRequest',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.purchaseRequestItem',
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $purchaseOrder,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        // Fetch Purchase Order only from the active branch.
        $purchaseOrder = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseOrder->status !== 'draft') {
            abort(422, 'Only draft purchase orders can be updated.');
        }

        $validated = $request->validate([
            'supplier_id' => [
                'sometimes',
                'required',
                'uuid',
                Rule::exists('suppliers', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            // branch_id is intentionally not accepted from request.

            'warehouse_id' => [
                'sometimes',
                'required',
                'uuid',
            ],

            'purchase_request_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:purchase_requests,id',
            ],
            'expected_date' => [
                'nullable',
                'date',
                'after_or_equal:order_date',
            ],
            'currency' => ['sometimes', 'required', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],

            'items' => ['sometimes', 'required', 'array', 'min:1'],

            'items.*.purchase_request_item_id' => [
                'nullable',
                'uuid',
                'distinct',
            ],

            'items.*.product_id' => [
                'required_with:items',
                'uuid',
                'exists:products,id',
            ],

            'items.*.unit_id' => [
                'required_with:items',
                'uuid',
                'exists:units,id',
            ],

            'items.*.quantity' => [
                'required_with:items',
                'numeric',
                'gt:0',
            ],

            'items.*.unit_cost' => [
                'required_with:items',
                'numeric',
                'min:0',
            ],

            'items.*.discount_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'items.*.tax_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'items.*.notes' => ['nullable', 'string'],
        ]);

        $supplierId = $validated['supplier_id'] ?? $purchaseOrder->supplier_id;
        $warehouseId = $validated['warehouse_id'] ?? $purchaseOrder->warehouse_id;

        // Validate supplier against active company.
        $supplier = \App\Models\Supplier::query()
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->findOrFail($supplierId);

        // Validate warehouse against active branch.
        $warehouse = \App\Models\Warehouse::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'active')
            ->findOrFail($warehouseId);

        $purchaseRequestId = array_key_exists('purchase_request_id', $validated)
            ? $validated['purchase_request_id']
            : $purchaseOrder->purchase_request_id;

        // Validate products and purchase units.
        if (isset($validated['items'])) {
            $this->validateItems($validated['items'], $companyId);
        }

        // Capture old values before updating.
        $oldValues = $purchaseOrder->getAttributes();

        return DB::transaction(function () use (
            $validated,
            $purchaseOrder,
            $supplier,
            $branch,
            $companyId,
            $warehouseId,
            $purchaseRequestId,
            $oldValues
        ) {
            $items = $validated['items'] ?? null;

            // Lock and validate linked Purchase Request.
            $purchaseRequest = null;

            if ($purchaseRequestId) {
                $purchaseRequest = PurchaseRequest::query()
                    ->where('branch_id', $branch->id)
                    ->whereHas('branch', function ($query) use ($companyId) {
                        $query->where('company_id', $companyId);
                    })
                    ->lockForUpdate()
                    ->findOrFail($purchaseRequestId);

                if ($purchaseRequest->status !== 'approved') {
                    abort(422, 'Only approved purchase requests can be used.');
                }

                if (
                    $purchaseRequest->warehouse_id &&
                    $purchaseRequest->warehouse_id !== $warehouseId
                ) {
                    abort(422, 'Purchase order warehouse must match purchase request warehouse.');
                }
            }

            // Update Purchase Order.
            $purchaseOrder->update([
                'supplier_id' => $supplier->id,
                'branch_id' => $branch->id,
                'warehouse_id' => $warehouseId,
                'purchase_request_id' => $purchaseRequestId,
                
                'expected_date' => $validated['expected_date'] ?? $purchaseOrder->expected_date,
                'currency' => $validated['currency'] ?? $purchaseOrder->currency,
                'notes' => $validated['notes'] ?? $purchaseOrder->notes,
            ]);

            if ($items !== null) {
                $preparedItems = [];

                $subtotal = 0;
                $discountTotal = 0;
                $taxTotal = 0;
                $totalAmount = 0;

                foreach ($items as $item) {
                    $unitDetails = $this->getPurchaseUnitDetails(
                        $item['product_id'],
                        $item['unit_id']
                    );

                    if (!$unitDetails || $unitDetails->conversion_factor <= 0) {
                        abort(422, 'Invalid purchase unit selected.');
                    }

                    $conversionFactor = (float) $unitDetails->conversion_factor;
                    $quantity = (float) $item['quantity'];
                    $baseQuantity = $quantity * $conversionFactor;

                    $gross = $quantity * (float) $item['unit_cost'];
                    $discount = (float) ($item['discount_amount'] ?? 0);
                    $tax = (float) ($item['tax_amount'] ?? 0);

                    if ($discount > $gross) {
                        abort(422, 'Discount cannot exceed item gross amount.');
                    }

                    $lineTotal = $gross - $discount + $tax;

                    if ($purchaseRequest) {
                        $requestItemId = $item['purchase_request_item_id'] ?? null;

                        if (!$requestItemId) {
                            abort(422, 'Purchase request item ID is required for PR-based purchase orders.');
                        }

                        $requestItem = $purchaseRequest->items()
                            ->whereKey($requestItemId)
                            ->firstOrFail();

                        if ($requestItem->product_id !== $item['product_id']) {
                            abort(422, 'Selected product does not match purchase request item.');
                        }

                        $requestUnit = DB::table('product_units')
                            ->where('product_id', $requestItem->product_id)
                            ->where('unit_id', $requestItem->unit_id)
                            ->where('status', 'active')
                            ->first();

                        if (!$requestUnit || $requestUnit->conversion_factor <= 0) {
                            abort(422, 'Purchase request unit conversion is invalid.');
                        }

                        $requestedBaseQuantity =
                            (float) $requestItem->quantity *
                            (float) $requestUnit->conversion_factor;

                        $alreadyAllocated = DB::table('purchase_order_items')
                            ->join(
                                'purchase_orders',
                                'purchase_orders.id',
                                '=',
                                'purchase_order_items.purchase_order_id'
                            )
                            ->where(
                                'purchase_order_items.purchase_request_item_id',
                                $requestItemId
                            )
                            ->where('purchase_orders.id', '!=', $purchaseOrder->id)
                            ->whereNotIn('purchase_orders.status', ['cancelled'])
                            ->sum('purchase_order_items.base_quantity');

                        $currentAllocated = collect($items)
                            ->where('purchase_request_item_id', $requestItemId)
                            ->sum(function ($allocatedItem) {
                                $details = $this->getPurchaseUnitDetails(
                                    $allocatedItem['product_id'],
                                    $allocatedItem['unit_id']
                                );

                                return (float) $allocatedItem['quantity'] *
                                    (float) ($details->conversion_factor ?? 0);
                            });

                        if (
                            $alreadyAllocated + $currentAllocated >
                            $requestedBaseQuantity + 0.00000001
                        ) {
                            abort(422, 'Purchase order quantity exceeds remaining purchase request quantity.');
                        }
                    } elseif (!empty($item['purchase_request_item_id'])) {
                        abort(422, 'Purchase request item cannot be selected for a direct purchase order.');
                    }

                    $preparedItems[] = [
                        'purchase_request_item_id' => $purchaseRequest
                            ? $item['purchase_request_item_id']
                            : null,

                        'product_id' => $item['product_id'],
                        'unit_id' => $item['unit_id'],
                        'quantity' => $quantity,
                        'conversion_factor' => $conversionFactor,
                        'base_quantity' => $baseQuantity,
                        'received_quantity' => 0,
                        'unit_cost' => $item['unit_cost'],
                        'discount_amount' => $discount,
                        'tax_amount' => $tax,
                        'total_amount' => $lineTotal,
                        'notes' => $item['notes'] ?? null,
                    ];

                    $subtotal += $gross;
                    $discountTotal += $discount;
                    $taxTotal += $tax;
                    $totalAmount += $lineTotal;
                }

                // Replace existing items after validating all new items.
                $purchaseOrder->items()->delete();
                $purchaseOrder->items()->createMany($preparedItems);

                $purchaseOrder->update([
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountTotal,
                    'tax_amount' => $taxTotal,
                    'total_amount' => $totalAmount,
                ]);
            }

            // Audit log.
            $updatedOrder = $purchaseOrder->fresh();

            $this->auditService->log(
                auditable: $updatedOrder,
                action: 'updated',
                oldValues: $oldValues,
                newValues: $updatedOrder->getAttributes(),
                description: 'Purchase order updated successfully.',
                metadata: [
                    'order_number' => $updatedOrder->order_number,
                    'supplier_id' => $updatedOrder->supplier_id,
                    'purchase_request_id' => $updatedOrder->purchase_request_id,
                    'items_updated' => $items !== null,
                    'items_count' => $updatedOrder->items()->count(),
                    'total_amount' => $updatedOrder->total_amount,
                ],
                companyId: $companyId,
                branchId: $branch->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Purchase order updated successfully.',
                'data' => $updatedOrder->load([
                    'supplier',
                    'branch',
                    'warehouse',
                    'purchaseRequest',
                    'items.product',
                    'items.unit',
                    'items.purchaseRequestItem',
                ]),
            ]);
        });
    }

    public function submit(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseOrder = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseOrder->status !== 'draft') {
            abort(422, 'Only draft purchase orders can be submitted.');
        }

        if (!$purchaseOrder->items()->exists()) {
            abort(422, 'Purchase order must have at least one item.');
        }

        return DB::transaction(function () use (
            $purchaseOrder,
            $branch,
            $companyId
        ) {
            $oldValues = $purchaseOrder->getAttributes();

            $purchaseOrder->update([
                'status' => 'pending',
            ]);

            $updatedOrder = $purchaseOrder->fresh();

            $this->auditService->log(
                auditable: $updatedOrder,
                action: 'submitted',
                oldValues: $oldValues,
                newValues: $updatedOrder->getAttributes(),
                description: 'Purchase order submitted successfully.',
                metadata: [
                    'order_number' => $updatedOrder->order_number,
                    'supplier_id' => $updatedOrder->supplier_id,
                    'items_count' => $updatedOrder->items()->count(),
                    'total_amount' => $updatedOrder->total_amount,
                    'previous_status' => 'draft',
                    'new_status' => 'pending',
                ],
                companyId: $companyId,
                branchId: $branch->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Purchase order submitted successfully.',
                'data' => $updatedOrder->load([
                    'supplier',
                    'branch',
                    'warehouse',
                    'items.product',
                    'items.unit',
                ]),
            ]);
        });
    }

    public function approve(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseOrder = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if ($purchaseOrder->status !== 'pending') {
            abort(422, 'Only pending purchase orders can be approved.');
        }

        return DB::transaction(function () use ($purchaseOrder, $branch, $companyId) {
            $oldValues = $purchaseOrder->getAttributes();

            $purchaseOrder->update([
                'status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            $approvedOrder = $purchaseOrder->fresh();

            $this->auditService->log(
                auditable: $approvedOrder,
                action: 'approved',
                oldValues: $oldValues,
                newValues: $approvedOrder->getAttributes(),
                description: 'Purchase order approved successfully.',
                metadata: [
                    'order_number' => $approvedOrder->order_number,
                    'supplier_id' => $approvedOrder->supplier_id,
                    'items_count' => $approvedOrder->items()->count(),
                    'total_amount' => $approvedOrder->total_amount,
                    'previous_status' => 'pending',
                    'new_status' => 'approved',
                ],
                companyId: $companyId,
                branchId: $branch->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Purchase order approved successfully.',
                'data' => $approvedOrder->load([
                    'supplier',
                    'branch',
                    'warehouse',
                    'creator',
                    'approver',
                    'items.product',
                    'items.unit',
                ]),
            ]);
        });
    }

    public function cancel(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseOrder = PurchaseOrder::query()
            ->where('branch_id', $branch->id)
            ->whereHas('branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->findOrFail($id);

        if (!in_array($purchaseOrder->status, ['draft', 'pending', 'approved'])) {
            abort(422, 'This purchase order cannot be cancelled.');
        }

        return DB::transaction(function () use ($purchaseOrder, $branch, $companyId) {
            $oldValues = $purchaseOrder->getAttributes();

            $purchaseOrder->update([
                'status' => 'cancelled',
            ]);

            $cancelledOrder = $purchaseOrder->fresh();

            $this->auditService->log(
                auditable: $cancelledOrder,
                action: 'cancelled',
                oldValues: $oldValues,
                newValues: $cancelledOrder->getAttributes(),
                description: 'Purchase order cancelled.',
                metadata: [
                    'order_number' => $cancelledOrder->order_number,
                    'supplier_id' => $cancelledOrder->supplier_id,
                    'previous_status' => $oldValues['status'],
                    'new_status' => 'cancelled',
                ],
                companyId: $companyId,
                branchId: $branch->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Purchase order cancelled successfully.',
                'data' => $cancelledOrder->load([
                    'supplier',
                    'branch',
                    'warehouse',
                    'items.product',
                    'items.unit',
                ]),
            ]);
        });
    }
}
