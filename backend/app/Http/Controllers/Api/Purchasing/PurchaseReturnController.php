<?php

namespace App\Http\Controllers\Api\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseReturnController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
        protected JournalEntryService $journalEntryService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $query = PurchaseReturn::query()
            ->where('branch_id', $branch->id)
            ->whereHas('supplier', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            })
            ->with([
                'supplier:id,name',
                'branch:id,name',
                'warehouse:id,name',
                'goodsReceipt:id,receipt_number,receipt_date',
                'creator:id,name',
                'approver:id,name',
            ]);

        // Status filter
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Supplier filter
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        // Warehouse filter
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        // Date filters
        if ($request->filled('from_date')) {
            $query->whereDate('return_date', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('return_date', '<=', $request->to_date);
        }

        // Search
        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($supplierQuery) use ($search) {
                        $supplierQuery->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('goodsReceipt', function ($grnQuery) use ($search) {
                        $grnQuery->where('receipt_number', 'like', "%{$search}%");
                    });
            });
        }

        $returns = $query
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return response()->json($returns);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'goods_receipt_id' => [
                'required',
                'uuid',
                'exists:goods_receipts,id',
            ],
            'return_number' => [
                'required',
                'string',
                'max:255',
            ],
            'return_date' => [
                'required',
                'date',
            ],
            'reason' => [
                'nullable',
                'string',
                'max:255',
            ],
            'notes' => [
                'nullable',
                'string',
            ],
            'items' => [
                'required',
                'array',
                'min:1',
            ],
            'items.*.goods_receipt_item_id' => [
                'required',
                'uuid',
                'distinct',
            ],
            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],
            'items.*.notes' => [
                'nullable',
                'string',
            ],
        ]);

        return DB::transaction(function () use (
            $validated,
            $branch,
            $companyId
        ) {

            // 1. Find and lock posted GRN within active branch.
            $goodsReceipt = GoodsReceipt::whereHas(
                'purchaseOrder',
                function ($query) use ($branch, $companyId) {
                    $query->where('branch_id', $branch->id)
                        ->whereHas('branch', function ($branchQuery) use ($companyId) {
                            $branchQuery->where('company_id', $companyId);
                        });
                }
            )
                ->lockForUpdate()
                ->findOrFail($validated['goods_receipt_id']);

            if ($goodsReceipt->status !== 'posted') {
                abort(422, 'Purchase return can only be created against a posted goods receipt.');
            }

            // 2. Get linked purchase order.
            $purchaseOrder = PurchaseOrder::where('branch_id', $branch->id)
                ->where('supplier_id', $goodsReceipt->purchaseOrder->supplier_id)
                ->findOrFail($goodsReceipt->purchase_order_id);

            // 3. Lock original GRN items.
            $receiptItems = GoodsReceiptItem::where(
                'goods_receipt_id',
                $goodsReceipt->id
            )
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // 4. Validate return number.
            $numberExists = PurchaseReturn::where(
                'warehouse_id',
                $goodsReceipt->warehouse_id
            )
                ->where('return_number', $validated['return_number'])
                ->exists();

            if ($numberExists) {
                abort(422, 'This return number already exists for this warehouse.');
            }

            // 5. Create draft purchase return.
            $purchaseReturn = PurchaseReturn::create([
                'supplier_id' => $purchaseOrder->supplier_id,
                'branch_id' => $branch->id,
                'warehouse_id' => $goodsReceipt->warehouse_id,
                'goods_receipt_id' => $goodsReceipt->id,
                'return_number' => $validated['return_number'],
                'return_date' => $validated['return_date'],
                'status' => 'draft',
                'reason' => $validated['reason'] ?? null,
                'total_amount' => 0,
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $totalAmount = 0;
            $preparedItems = [];

            // 6. Process return items.
            foreach ($validated['items'] as $item) {

                $receiptItem = $receiptItems->get(
                    $item['goods_receipt_item_id']
                );

                if (!$receiptItem) {
                    abort(422, 'Selected item does not belong to this goods receipt.');
                }

                $quantity = (float) $item['quantity'];
                $conversionFactor = (float) $receiptItem->conversion_factor;

                if ($conversionFactor <= 0) {
                    abort(422, 'Invalid conversion factor found in GRN item.');
                }

                // 7. Calculate previously reserved and posted returns.
                $previouslyReturnedQuantity = (float) PurchaseReturnItem::where(
                    'goods_receipt_item_id',
                    $receiptItem->id
                )
                    ->whereHas('purchaseReturn', function ($query) {
                        $query->whereIn('status', [
                            'draft',
                            'approved',
                            'posted',
                        ]);
                    })
                    ->sum('quantity');

                $remainingQuantity =
                    (float) $receiptItem->received_quantity
                    - $previouslyReturnedQuantity;

                if ($quantity > $remainingQuantity + 0.00000001) {
                    abort(
                        422,
                        "Return quantity exceeds remaining returnable quantity for product ID: {$receiptItem->product_id}. Remaining quantity: {$remainingQuantity}"
                    );
                }

                // 8. Calculate base quantity and amount.
                $baseQuantity = $quantity * $conversionFactor;

                $unitCost = (float) $receiptItem->unit_cost;

                $itemTotal = round($quantity * $unitCost, 2);

                if ($itemTotal <= 0) {
                    abort(422, 'Purchase return item value must be greater than zero.');
                }

                $preparedItems[] = [
                    'purchase_return_id' => $purchaseReturn->id,
                    'goods_receipt_item_id' => $receiptItem->id,
                    'product_id' => $receiptItem->product_id,
                    'unit_id' => $receiptItem->unit_id,
                    'quantity' => $quantity,
                    'conversion_factor' => $conversionFactor,
                    'base_quantity' => $baseQuantity,
                    'unit_cost' => $unitCost,
                    'total_amount' => $itemTotal,
                    'notes' => $item['notes'] ?? null,
                ];

                $totalAmount += $itemTotal;
            }

            // 9. Save return items.
            $purchaseReturn->items()->createMany(
                array_map(function ($item) {
                    unset($item['purchase_return_id']);
                    return $item;
                }, $preparedItems)
            );

            // 10. Update return total.
            $purchaseReturn->total_amount = round($totalAmount, 2);
            $purchaseReturn->save();

            // 11. Audit purchase return.
            $this->auditService->log(
                $purchaseReturn,
                'created',
                null,
                $purchaseReturn->getAttributes(),
                'Purchase return created successfully.',
                [
                    'goods_receipt_id' => $goodsReceipt->id,
                    'supplier_id' => $purchaseOrder->supplier_id,
                    'items_count' => count($preparedItems),
                    'total_amount' => $purchaseReturn->total_amount,
                ],
                auth()->user(),
                $companyId,
                $branch->id
            );

            // 12. Audit return items.
            foreach ($purchaseReturn->items as $returnItem) {
                $this->auditService->log(
                    $returnItem,
                    'created',
                    null,
                    $returnItem->getAttributes(),
                    'Purchase return item created.',
                    [
                        'purchase_return_id' => $purchaseReturn->id,
                        'goods_receipt_item_id' => $returnItem->goods_receipt_item_id,
                    ],
                    auth()->user(),
                    $companyId,
                    $branch->id
                );
            }

            return response()->json([
                'message' => 'Purchase return created successfully.',
                'data' => $purchaseReturn->fresh()->load([
                    'supplier',
                    'branch',
                    'warehouse',
                    'goodsReceipt',
                    'creator',
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem',
                ]),
            ], 201);
        });
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $purchaseReturn = PurchaseReturn::query()
            ->where('branch_id', $branch->id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->with([
                'supplier',
                'branch',
                'warehouse',
                'goodsReceipt.purchaseOrder',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.goodsReceiptItem',
            ])
            ->findOrFail($id);

        return response()->json([
            'data' => $purchaseReturn,
        ]);
    }

public function update(Request $request, string $id)
{
    $branch = $this->currentBranch($request);
    $companyId = $branch->company_id;

    $validated = $request->validate([
        'return_number' => [
            'required',
            'string',
            'max:255',
        ],
        'return_date' => [
            'required',
            'date',
        ],
        'reason' => [
            'nullable',
            'string',
            'max:255',
        ],
        'notes' => [
            'nullable',
            'string',
        ],
        'items' => [
            'required',
            'array',
            'min:1',
        ],
        'items.*.goods_receipt_item_id' => [
            'required',
            'uuid',
            'distinct',
        ],
        'items.*.quantity' => [
            'required',
            'numeric',
            'gt:0',
        ],
        'items.*.notes' => [
            'nullable',
            'string',
        ],
    ]);

    return DB::transaction(function () use (
        $validated,
        $id,
        $branch,
        $companyId
    ) {

        // 1. Lock purchase return within active branch.
        $purchaseReturn = PurchaseReturn::where('branch_id', $branch->id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->lockForUpdate()
            ->findOrFail($id);

        if ($purchaseReturn->status !== 'draft') {
            abort(422, 'Only draft purchase returns can be updated.');
        }

        // 2. Lock original GRN.
        $goodsReceipt = GoodsReceipt::whereHas(
            'purchaseOrder',
            function ($query) use ($branch, $companyId) {
                $query->where('branch_id', $branch->id)
                    ->whereHas('branch', function ($branchQuery) use ($companyId) {
                        $branchQuery->where('company_id', $companyId);
                    });
            }
        )
            ->lockForUpdate()
            ->findOrFail($purchaseReturn->goods_receipt_id);

        if ($goodsReceipt->status !== 'posted') {
            abort(422, 'Purchase return requires a posted goods receipt.');
        }

        // 3. Validate return number uniqueness.
        $numberExists = PurchaseReturn::where(
            'warehouse_id',
            $purchaseReturn->warehouse_id
        )
            ->where('return_number', $validated['return_number'])
            ->where('id', '!=', $purchaseReturn->id)
            ->exists();

        if ($numberExists) {
            abort(422, 'This return number already exists for this warehouse.');
        }

        // 4. Lock original GRN items.
        $receiptItemIds = collect($validated['items'])
            ->pluck('goods_receipt_item_id')
            ->unique()
            ->values();

        $receiptItems = GoodsReceiptItem::where(
            'goods_receipt_id',
            $goodsReceipt->id
        )
            ->whereIn('id', $receiptItemIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($receiptItems->count() !== $receiptItemIds->count()) {
            abort(422, 'One or more selected items do not belong to this goods receipt.');
        }

        // 5. Capture old values.
        $oldValues = $purchaseReturn->getAttributes();

        $oldItems = $purchaseReturn->items()
            ->get()
            ->map(fn ($item) => $item->getAttributes())
            ->values()
            ->all();

        // 6. Prepare updated items.
        $preparedItems = [];
        $totalAmount = 0;

        foreach ($validated['items'] as $item) {

            $receiptItem = $receiptItems->get(
                $item['goods_receipt_item_id']
            );

            $quantity = (float) $item['quantity'];
            $conversionFactor = (float) $receiptItem->conversion_factor;

            if ($conversionFactor <= 0) {
                abort(422, 'Invalid conversion factor found in GRN item.');
            }

            // Exclude current return from previous reservations.
            $previouslyReturnedQuantity = (float) PurchaseReturnItem::where(
                'goods_receipt_item_id',
                $receiptItem->id
            )
                ->where('purchase_return_id', '!=', $purchaseReturn->id)
                ->whereHas('purchaseReturn', function ($query) {
                    $query->whereIn('status', [
                        'draft',
                        'approved',
                        'posted',
                    ]);
                })
                ->sum('quantity');

            $remainingQuantity =
                (float) $receiptItem->received_quantity
                - $previouslyReturnedQuantity;

            if ($quantity > $remainingQuantity + 0.00000001) {
                abort(
                    422,
                    "Return quantity exceeds remaining returnable quantity for product ID: {$receiptItem->product_id}. Remaining quantity: {$remainingQuantity}"
                );
            }

            $baseQuantity = $quantity * $conversionFactor;
            $unitCost = (float) $receiptItem->unit_cost;
            $itemTotal = round($quantity * $unitCost, 2);

            if ($itemTotal <= 0) {
                abort(422, 'Purchase return item value must be greater than zero.');
            }

            $preparedItems[] = [
                'goods_receipt_item_id' => $receiptItem->id,
                'product_id' => $receiptItem->product_id,
                'unit_id' => $receiptItem->unit_id,
                'quantity' => $quantity,
                'conversion_factor' => $conversionFactor,
                'base_quantity' => $baseQuantity,
                'unit_cost' => $unitCost,
                'total_amount' => $itemTotal,
                'notes' => $item['notes'] ?? null,
            ];

            $totalAmount += $itemTotal;
        }

        // 7. Update return header.
        $purchaseReturn->return_number = $validated['return_number'];
        $purchaseReturn->return_date = $validated['return_date'];
        $purchaseReturn->reason = $validated['reason'] ?? null;
        $purchaseReturn->notes = $validated['notes'] ?? null;
        $purchaseReturn->total_amount = round($totalAmount, 2);
        $purchaseReturn->save();

        // 8. Replace existing items.
        $purchaseReturn->items()->delete();

        $purchaseReturn->items()->createMany($preparedItems);

        // 9. Audit updated return.
        $this->auditService->log(
            $purchaseReturn,
            'updated',
            $oldValues,
            $purchaseReturn->fresh()->getAttributes(),
            'Purchase return updated successfully.',
            [
                'old_items' => $oldItems,
                'new_items_count' => count($preparedItems),
                'total_amount' => $purchaseReturn->total_amount,
            ],
            auth()->user(),
            $companyId,
            $branch->id
        );

        // 10. Audit updated items.
        foreach ($purchaseReturn->items()->get() as $returnItem) {
            $this->auditService->log(
                $returnItem,
                'created',
                null,
                $returnItem->getAttributes(),
                'Purchase return item created or replaced during update.',
                [
                    'purchase_return_id' => $purchaseReturn->id,
                    'goods_receipt_item_id' => $returnItem->goods_receipt_item_id,
                ],
                auth()->user(),
                $companyId,
                $branch->id
            );
        }

        return response()->json([
            'message' => 'Purchase return updated successfully.',
            'data' => $purchaseReturn->fresh()->load([
                'supplier',
                'branch',
                'warehouse',
                'goodsReceipt',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.goodsReceiptItem',
            ]),
        ]);
    });
}

public function approve(Request $request, string $id)
{
    $branch = $this->currentBranch($request);
    $companyId = $branch->company_id;

    return DB::transaction(function () use ($id, $branch, $companyId) {

        $purchaseReturn = PurchaseReturn::where('branch_id', $branch->id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->lockForUpdate()
            ->findOrFail($id);

        if ($purchaseReturn->status !== 'draft') {
            abort(422, 'Only draft purchase returns can be approved.');
        }

        $goodsReceipt = GoodsReceipt::whereHas(
            'purchaseOrder',
            function ($query) use ($branch, $companyId) {
                $query->where('branch_id', $branch->id)
                    ->whereHas('branch', function ($branchQuery) use ($companyId) {
                        $branchQuery->where('company_id', $companyId);
                    });
            }
        )
            ->lockForUpdate()
            ->findOrFail($purchaseReturn->goods_receipt_id);

        if ($goodsReceipt->status !== 'posted') {
            abort(422, 'Purchase return requires a posted goods receipt.');
        }

        $returnItems = $purchaseReturn->items()
            ->lockForUpdate()
            ->get();

        if ($returnItems->isEmpty()) {
            abort(422, 'Cannot approve a purchase return without items.');
        }

        foreach ($returnItems as $returnItem) {

            $receiptItem = GoodsReceiptItem::where(
                'goods_receipt_id',
                $goodsReceipt->id
            )
                ->lockForUpdate()
                ->findOrFail($returnItem->goods_receipt_item_id);

            $previouslyReturnedQuantity = (float) PurchaseReturnItem::where(
                'goods_receipt_item_id',
                $receiptItem->id
            )
                ->whereHas('purchaseReturn', function ($query) use ($purchaseReturn) {
                    $query->whereIn('status', ['approved', 'posted'])
                        ->where('id', '!=', $purchaseReturn->id);
                })
                ->sum('quantity');

            $remainingQuantity =
                (float) $receiptItem->received_quantity
                - $previouslyReturnedQuantity;

            if (
                (float) $returnItem->quantity >
                $remainingQuantity + 0.00000001
            ) {
                abort(
                    422,
                    "Return quantity exceeds remaining returnable quantity for product ID: {$receiptItem->product_id}."
                );
            }
        }

        $oldValues = [
            'status' => $purchaseReturn->status,
            'approved_by' => $purchaseReturn->approved_by,
            'approved_at' => $purchaseReturn->approved_at,
        ];

        $purchaseReturn->status = 'approved';
        $purchaseReturn->approved_by = auth()->id();
        $purchaseReturn->approved_at = now();
        $purchaseReturn->save();

        $this->auditService->log(
            $purchaseReturn,
            'approved',
            $oldValues,
            [
                'status' => $purchaseReturn->status,
                'approved_by' => $purchaseReturn->approved_by,
                'approved_at' => $purchaseReturn->approved_at,
            ],
            'Purchase return approved successfully.',
            [
                'goods_receipt_id' => $goodsReceipt->id,
                'items_count' => $returnItems->count(),
                'total_amount' => $purchaseReturn->total_amount,
            ],
            auth()->user(),
            $companyId,
            $branch->id
        );

        return response()->json([
            'message' => 'Purchase return approved successfully.',
            'data' => $purchaseReturn->fresh()->load([
                'supplier',
                'branch',
                'warehouse',
                'goodsReceipt',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.goodsReceiptItem',
            ]),
        ]);
    });
}

public function post(Request $request, string $id)
{
    $branch = $this->currentBranch($request);
    $companyId = $branch->company_id;

    return DB::transaction(function () use ($id, $branch, $companyId) {

        // 1. Lock purchase return.
        $purchaseReturn = PurchaseReturn::where('branch_id', $branch->id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->lockForUpdate()
            ->findOrFail($id);

        if ($purchaseReturn->status !== 'approved') {
            abort(422, 'Only approved purchase returns can be posted.');
        }

        // 2. Lock and verify original GRN.
        $goodsReceipt = GoodsReceipt::whereHas(
            'purchaseOrder',
            function ($query) use ($branch, $companyId) {
                $query->where('branch_id', $branch->id)
                    ->whereHas('branch', function ($branchQuery) use ($companyId) {
                        $branchQuery->where('company_id', $companyId);
                    });
            }
        )
            ->lockForUpdate()
            ->findOrFail($purchaseReturn->goods_receipt_id);

        if ($goodsReceipt->status !== 'posted') {
            abort(422, 'Original goods receipt must be posted.');
        }

        // 3. Lock return items.
        $returnItems = $purchaseReturn->items()
            ->lockForUpdate()
            ->get();

        if ($returnItems->isEmpty()) {
            abort(422, 'Purchase return has no items.');
        }

        // 4. Deduct stock.
        foreach ($returnItems as $item) {

            $stockBalance = StockBalance::where(
                'warehouse_id',
                $purchaseReturn->warehouse_id
            )
                ->where('product_id', $item->product_id)
                ->lockForUpdate()
                ->first();

            if (!$stockBalance) {
                abort(
                    422,
                    "Stock balance not found for product ID: {$item->product_id}."
                );
            }

            $availableQuantity =
                (float) $stockBalance->on_hand_quantity
                - (float) $stockBalance->reserved_quantity;

            $baseQuantity = (float) $item->base_quantity;

            if ($baseQuantity <= 0) {
                abort(422, 'Invalid return base quantity.');
            }

            if ($baseQuantity > $availableQuantity + 0.00000001) {
                abort(
                    422,
                    "Insufficient available stock for product ID: {$item->product_id}."
                );
            }

            $stockBalance->on_hand_quantity =
                (float) $stockBalance->on_hand_quantity - $baseQuantity;

            $stockBalance->save();

            // 5. Create outgoing stock movement.
            StockMovement::create([
                'warehouse_id' => $purchaseReturn->warehouse_id,
                'product_id' => $item->product_id,
                'unit_id' => $item->unit_id,
                'movement_type' => 'purchase_return',
                'direction' => 'out',
                'quantity' => $item->quantity,
                'conversion_factor' => $item->conversion_factor,
                'base_quantity' => $baseQuantity,
                'balance_after' => $stockBalance->on_hand_quantity,
                'reference_type' => $purchaseReturn->getMorphClass(),
                'reference_id' => $purchaseReturn->id,
                'notes' => $item->notes ?? $purchaseReturn->reason,
                'created_by' => auth()->id(),
                'created_at' => now(),
            ]);
        }

        // 6. Find open fiscal year and accounting period.
        $returnDate = $purchaseReturn->return_date;

        $fiscalYear = FiscalYear::where('company_id', $companyId)
            ->where('status', 'open')
            ->whereDate('start_date', '<=', $returnDate)
            ->whereDate('end_date', '>=', $returnDate)
            ->firstOrFail();

        $accountingPeriod = AccountingPeriod::where(
            'fiscal_year_id',
            $fiscalYear->id
        )
            ->where('status', 'open')
            ->whereDate('start_date', '<=', $returnDate)
            ->whereDate('end_date', '>=', $returnDate)
            ->firstOrFail();

        // 7. Find accounting control accounts.
        $inventoryAccount = ChartOfAccount::where('company_id', $companyId)
            ->where('code', '1131')
            ->where('status', true)
            ->where('is_control_account', true)
            ->firstOrFail();

        $grniAccount = ChartOfAccount::where('company_id', $companyId)
            ->where('code', '2160')
            ->where('status', true)
            ->where('is_control_account', true)
            ->firstOrFail();

        // 8. Calculate return value.
        $totalReturnValue = round(
            $returnItems->sum(function ($item) {
                return (float) $item->total_amount;
            }),
            2
        );

        if ($totalReturnValue <= 0) {
            abort(422, 'Purchase return amount must be greater than zero.');
        }

        // 9. Create and post journal entry.
        $journalEntry = $this->journalEntryService->createAndPost(
            [
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'accounting_period_id' => $accountingPeriod->id,
                'entry_date' => $returnDate,
                'reference_number' => $purchaseReturn->return_number,
                'description' => 'Purchase return: ' . $purchaseReturn->return_number,

                'lines' => [
                    [
                        'chart_of_account_id' => $grniAccount->id,
                        'debit' => $totalReturnValue,
                        'credit' => 0,
                        'description' => 'GRNI reversal against purchase return',
                    ],
                    [
                        'chart_of_account_id' => $inventoryAccount->id,
                        'debit' => 0,
                        'credit' => $totalReturnValue,
                        'description' => 'Inventory reduction against purchase return',
                    ],
                ],
            ],
            $companyId,
            $purchaseReturn,
            auth()->user(),
            [
                'purchase_return_id' => $purchaseReturn->id,
                'goods_receipt_id' => $goodsReceipt->id,
                'warehouse_id' => $purchaseReturn->warehouse_id,
            ]
        );

        // 10. Update purchase return status.
        $oldValues = [
            'status' => $purchaseReturn->status,
            'posted_at' => $purchaseReturn->posted_at,
        ];

        $purchaseReturn->status = 'posted';
        $purchaseReturn->posted_at = now();
        $purchaseReturn->save();

        // 11. Audit log.
        $this->auditService->log(
            $purchaseReturn,
            'posted',
            $oldValues,
            [
                'status' => $purchaseReturn->status,
                'posted_at' => $purchaseReturn->posted_at,
            ],
            'Purchase return posted successfully.',
            [
                'journal_entry_id' => $journalEntry->id,
                'goods_receipt_id' => $goodsReceipt->id,
                'total_amount' => $totalReturnValue,
                'items_count' => $returnItems->count(),
            ],
            auth()->user(),
            $companyId,
            $branch->id
        );

        return response()->json([
            'message' => 'Purchase return posted successfully.',
            'data' => $purchaseReturn->fresh()->load([
                'supplier',
                'branch',
                'warehouse',
                'goodsReceipt',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.goodsReceiptItem',
            ]),
            'journal_entry_id' => $journalEntry->id,
        ]);
    });
}

public function cancel(Request $request, string $id)
{
    $branch = $this->currentBranch($request);
    $companyId = $branch->company_id;

    return DB::transaction(function () use ($id, $branch, $companyId) {

        $purchaseReturn = PurchaseReturn::where('branch_id', $branch->id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->lockForUpdate()
            ->findOrFail($id);

        if (!in_array($purchaseReturn->status, ['draft', 'approved'])) {
            abort(
                422,
                'Only draft or approved purchase returns can be cancelled.'
            );
        }

        $oldValues = [
            'status' => $purchaseReturn->status,
        ];

        $purchaseReturn->status = 'cancelled';
        $purchaseReturn->save();

        $this->auditService->log(
            $purchaseReturn,
            'cancelled',
            $oldValues,
            [
                'status' => $purchaseReturn->status,
            ],
            'Purchase return cancelled successfully.',
            [
                'goods_receipt_id' => $purchaseReturn->goods_receipt_id,
                'total_amount' => $purchaseReturn->total_amount,
            ],
            auth()->user(),
            $companyId,
            $branch->id
        );

        return response()->json([
            'message' => 'Purchase return cancelled successfully.',
            'data' => $purchaseReturn->fresh()->load([
                'supplier',
                'branch',
                'warehouse',
                'goodsReceipt',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.goodsReceiptItem',
            ]),
        ]);
    });
}

}
