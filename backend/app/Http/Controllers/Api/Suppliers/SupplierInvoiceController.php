<?php

namespace App\Http\Controllers\Api\Suppliers;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierInvoiceStatusHistory;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierInvoiceController extends Controller
{
    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique()
            ->values();

        abort_if($companyIds->count() !== 1, 403, 'Company context not found.');

        return $companyIds->first();
    }

    private function branchIds()
    {
        return auth()->user()
            ->branches()
            ->pluck('branches.id');
    }

    private function recordStatusHistory(
        SupplierInvoice $invoice,
        ?string $oldStatus,
        string $newStatus,
        ?string $notes = null
    ): void {
        SupplierInvoiceStatusHistory::create([
            'supplier_invoice_id' => $invoice->id,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'changed_by' => auth()->id(),
            'notes' => $notes,
        ]);
    }

    public function index(Request $request)
    {
        $branchIds = $this->branchIds();

        $companyId = $this->companyId();

        $query = SupplierInvoice::query()
            ->with([
                'supplier:id,name,supplier_code',
                'branch:id,name',
                'purchaseOrder:id,order_number',
                'goodsReceipt:id,receipt_number',
            ])
            ->whereIn('branch_id', $branchIds)
            ->whereHas('supplier', function ($q) use ($companyId) {
                $q->where('company_id', $companyId);
            });

        if ($request->filled('branch_id')) {
            abort_unless(
                $branchIds->contains($request->branch_id),
                403,
                'You do not have access to this branch.'
            );

            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('supplier_invoice_number', 'like', "%{$search}%");
            });
        }

        $invoices = $query
            ->latest()
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $invoices,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'goods_receipt_id' => [
                'required',
                'uuid',
                'exists:goods_receipts,id',
            ],

            'invoice_number' => [
                'required',
                'string',
                'max:255',
            ],

            'supplier_invoice_number' => [
                'nullable',
                'string',
                'max:255',
            ],

            'invoice_date' => [
                'required',
                'date',
            ],

            'due_date' => [
                'nullable',
                'date',
                'after_or_equal:invoice_date',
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
                'exists:goods_receipt_items,id',
            ],

            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'items.*.unit_cost' => [
                'required',
                'numeric',
                'gte:0',
            ],

            'items.*.discount_amount' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'items.*.tax_amount' => [
                'nullable',
                'numeric',
                'gte:0',
            ],

            'items.*.notes' => [
                'nullable',
                'string',
            ],
        ]);

        return DB::transaction(function () use ($validated) {

            $companyId = $this->companyId();

            $goodsReceipt = GoodsReceipt::whereHas(
                'purchaseOrder.branch',
                function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                }
            )
                ->lockForUpdate()
                ->findOrFail($validated['goods_receipt_id']);

            $branchAccess = $this->branchIds()
                ->contains($goodsReceipt->purchaseOrder->branch_id);

            abort_unless(
                $branchAccess,
                403,
                'You do not have access to this goods receipt.'
            );

            if ($goodsReceipt->status !== 'posted') {
                abort(422, 'Supplier invoice can only be created against a posted goods receipt.');
            }

            $purchaseOrder = $goodsReceipt->purchaseOrder;

            $invoiceNumberExists = SupplierInvoice::where(
                'branch_id',
                $purchaseOrder->branch_id
            )
                ->where('invoice_number', $validated['invoice_number'])
                ->exists();

            if ($invoiceNumberExists) {
                abort(422, 'This invoice number already exists for the selected branch.');
            }

            $invoiceItems = [];

            $subtotal = 0;
            $discountTotal = 0;
            $taxTotal = 0;
            $totalAmount = 0;

            foreach ($validated['items'] as $item) {

                $receiptItem = GoodsReceiptItem::where(
                    'goods_receipt_id',
                    $goodsReceipt->id
                )
                    ->where('is_removed', false)
                    ->lockForUpdate()
                    ->find($item['goods_receipt_item_id']);

                if (!$receiptItem) {
                    abort(422, 'One or more selected items do not belong to this goods receipt.');
                }

                $alreadyInvoicedQuantity = $receiptItem
                    ->supplierInvoiceItems()
                    ->where('is_removed', false)
                    ->whereHas('supplierInvoice', function ($query) {
                        $query->where('status', '!=', 'cancelled');
                    })
                    ->sum('quantity');

                $remainingQuantity = (float) $receiptItem->received_quantity
                    - (float) $alreadyInvoicedQuantity;

                $invoiceQuantity = (float) $item['quantity'];

                if ($invoiceQuantity > $remainingQuantity) {
                    abort(
                        422,
                        "Invoice quantity exceeds remaining uninvoiced quantity for product: {$receiptItem->product->name}. Remaining quantity: {$remainingQuantity}"
                    );
                }

                $unitCost = (float) $item['unit_cost'];

                $grossAmount = round($invoiceQuantity * $unitCost, 2);

                $discountAmount = round(
                    (float) ($item['discount_amount'] ?? 0),
                    2
                );

                $taxAmount = round(
                    (float) ($item['tax_amount'] ?? 0),
                    2
                );

                if ($discountAmount > $grossAmount) {
                    abort(422, 'Discount cannot exceed item gross amount.');
                }

                $itemTotal = round(
                    $grossAmount - $discountAmount + $taxAmount,
                    2
                );

                $invoiceItems[] = [
                    'goods_receipt_item_id' => $receiptItem->id,
                    'product_id' => $receiptItem->product_id,
                    'unit_id' => $receiptItem->unit_id,
                    'quantity' => $invoiceQuantity,
                    'unit_cost' => $unitCost,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => $taxAmount,
                    'total_amount' => $itemTotal,
                    'notes' => $item['notes'] ?? null,
                ];

                $subtotal += $grossAmount;
                $discountTotal += $discountAmount;
                $taxTotal += $taxAmount;
                $totalAmount += $itemTotal;
            }

            $subtotal = round($subtotal, 2);
            $discountTotal = round($discountTotal, 2);
            $taxTotal = round($taxTotal, 2);
            $totalAmount = round($totalAmount, 2);

            $supplierInvoice = SupplierInvoice::create([
                'supplier_id' => $purchaseOrder->supplier_id,
                'purchase_order_id' => $purchaseOrder->id,
                'goods_receipt_id' => $goodsReceipt->id,
                'branch_id' => $purchaseOrder->branch_id,

                'invoice_number' => $validated['invoice_number'],
                'supplier_invoice_number' => $validated['supplier_invoice_number'] ?? null,

                'invoice_date' => $validated['invoice_date'],
                'due_date' => $validated['due_date'] ?? null,

                'status' => 'draft',
                'currency' => $purchaseOrder->currency,

                'subtotal' => $subtotal,
                'discount_amount' => $discountTotal,
                'tax_amount' => $taxTotal,
                'total_amount' => $totalAmount,

                'paid_amount' => 0,
                'balance_amount' => $totalAmount,

                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $this->recordStatusHistory(
                $supplierInvoice,
                null,
                'draft',
                'Supplier invoice created.'
            );

            foreach ($invoiceItems as $invoiceItem) {

                $createdItem = $supplierInvoice->items()->create($invoiceItem);

                app(AuditService::class)->log(
                    $createdItem,
                    'created',
                    null,
                    $invoiceItem,
                    'Supplier invoice item created.',
                    [],
                    auth()->user(),
                    $companyId,
                    $purchaseOrder->branch_id
                );
            }

            app(AuditService::class)->log(
                $supplierInvoice,
                'created',
                null,
                [
                    'supplier_id' => $supplierInvoice->supplier_id,
                    'goods_receipt_id' => $supplierInvoice->goods_receipt_id,
                    'invoice_number' => $supplierInvoice->invoice_number,
                    'supplier_invoice_number' => $supplierInvoice->supplier_invoice_number,
                    'invoice_date' => $supplierInvoice->invoice_date,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discountTotal,
                    'tax_amount' => $taxTotal,
                    'total_amount' => $totalAmount,
                    'status' => 'draft',
                    'items_count' => count($invoiceItems),
                ],
                'Supplier invoice draft created.',
                [],
                auth()->user(),
                $companyId,
                $purchaseOrder->branch_id
            );

            return response()->json([
                'message' => 'Supplier invoice draft created successfully.',
                'data' => $supplierInvoice->load([
                    'supplier',
                    'branch',
                    'purchaseOrder',
                    'goodsReceipt',
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem',
                ]),
            ], 201);
        });
    }

    public function show(string $id)
    {
        $branchIds = $this->branchIds();

        $invoice = SupplierInvoice::with([
            'supplier',
            'branch',
            'purchaseOrder',
            'goodsReceipt',
            'items.product',
            'items.unit',
            'items.goodsReceiptItem',
            'statusHistories.changedBy',
        ])
            ->whereIn('branch_id', $branchIds)
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $invoice,
        ]);
    }

    public function removeItem(string $invoiceId, string $itemId)
    {
        $branchIds = $this->branchIds();

        return DB::transaction(function () use ($invoiceId, $itemId, $branchIds) {

            $invoice = SupplierInvoice::whereIn('branch_id', $branchIds)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            abort_unless($invoice->status === 'draft', 422, 'Only draft invoices can be edited.');

            $item = SupplierInvoiceItem::where('supplier_invoice_id', $invoice->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($item->is_removed, 422, 'Invoice item is already removed.');

            $item->update([
                'is_removed' => true,
            ]);

            $activeItems = $invoice->items()
                ->where('is_removed', false)
                ->get();

            $subtotal = 0;
            $discountAmount = 0;
            $taxAmount = 0;
            $totalAmount = 0;

            foreach ($activeItems as $activeItem) {
                $grossAmount = (float) $activeItem->quantity * (float) $activeItem->unit_cost;

                $subtotal += $grossAmount;
                $discountAmount += (float) $activeItem->discount_amount;
                $taxAmount += (float) $activeItem->tax_amount;
                $totalAmount += (float) $activeItem->total_amount;
            }

            $oldStatus = $invoice->status;

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'balance_amount' => $totalAmount - (float) $invoice->paid_amount,
            ]);

            $this->recordStatusHistory(
                $invoice,
                $oldStatus,
                'posted',
                'Supplier invoice posted successfully.'
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice item removed successfully.',
                'data' => $invoice->fresh()->load('items.product', 'items.unit'),
            ]);
        });
    }

    public function updateItem(Request $request, string $invoiceId, string $itemId)
    {
        $validated = $request->validate([
            'quantity' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'unit_cost' => ['sometimes', 'required', 'numeric', 'min:0'],
            'discount_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'tax_amount' => ['sometimes', 'required', 'numeric', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        abort_if(empty($validated), 422, 'At least one field is required.');

        $branchIds = $this->branchIds();

        return DB::transaction(function () use (
            $validated,
            $invoiceId,
            $itemId,
            $branchIds
        ) {

            $invoice = SupplierInvoice::whereIn('branch_id', $branchIds)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            abort_unless(
                $invoice->status === 'draft',
                422,
                'Only draft invoices can be edited.'
            );

            $item = SupplierInvoiceItem::where('supplier_invoice_id', $invoice->id)
                ->where('id', $itemId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($item->is_removed, 422, 'Removed invoice items cannot be edited.');

            $oldValues = $item->only([
                'quantity',
                'unit_cost',
                'discount_amount',
                'tax_amount',
                'total_amount',
                'notes',
            ]);

            $quantity = (float) ($validated['quantity'] ?? $item->quantity);
            $unitCost = (float) ($validated['unit_cost'] ?? $item->unit_cost);
            $discountAmount = (float) ($validated['discount_amount'] ?? $item->discount_amount);
            $taxAmount = (float) ($validated['tax_amount'] ?? $item->tax_amount);

            $grossAmount = round($quantity * $unitCost, 2);

            abort_if(
                $discountAmount > $grossAmount,
                422,
                'Discount cannot exceed the item gross amount.'
            );

            $totalAmount = round(
                $grossAmount - $discountAmount + $taxAmount,
                2
            );

            // Revalidate quantity against the linked GRN item.
            $receiptItem = GoodsReceiptItem::where('id', $item->goods_receipt_item_id)
                ->where('goods_receipt_id', $invoice->goods_receipt_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $receiptItem->is_removed,
                422,
                'Linked goods receipt item has been removed.'
            );

            // Other active invoices' quantities, excluding this invoice.
            $alreadyInvoicedQuantity = SupplierInvoiceItem::where(
                    'goods_receipt_item_id',
                    $receiptItem->id
                )
                ->where('is_removed', false)
                ->where('supplier_invoice_id', '!=', $invoice->id)
                ->whereHas('supplierInvoice', function ($query) {
                    $query->where('status', '!=', 'cancelled');
                })
                ->sum('quantity');

            // Other active items in the same draft invoice.
            $otherInvoiceQuantity = SupplierInvoiceItem::where(
                    'supplier_invoice_id',
                    $invoice->id
                )
                ->where('goods_receipt_item_id', $receiptItem->id)
                ->where('is_removed', false)
                ->where('id', '!=', $item->id)
                ->sum('quantity');

            $remainingQuantity = (float) $receiptItem->received_quantity
                - (float) $alreadyInvoicedQuantity
                - (float) $otherInvoiceQuantity;

            abort_if(
                $quantity > $remainingQuantity,
                422,
                'Quantity exceeds the remaining uninvoiced GRN quantity.'
            );

            $item->update([
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'notes' => $validated['notes'] ?? $item->notes,
            ]);

            // Recalculate invoice totals.
            $activeItems = $invoice->items()
                ->where('is_removed', false)
                ->get();

            $subtotal = 0;
            $totalDiscount = 0;
            $totalTax = 0;
            $invoiceTotal = 0;

            foreach ($activeItems as $activeItem) {
                $subtotal += (float) $activeItem->quantity
                    * (float) $activeItem->unit_cost;

                $totalDiscount += (float) $activeItem->discount_amount;
                $totalTax += (float) $activeItem->tax_amount;
                $invoiceTotal += (float) $activeItem->total_amount;
            }

            $subtotal = round($subtotal, 2);
            $totalDiscount = round($totalDiscount, 2);
            $totalTax = round($totalTax, 2);
            $invoiceTotal = round($invoiceTotal, 2);

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $totalDiscount,
                'tax_amount' => $totalTax,
                'total_amount' => $invoiceTotal,
                'balance_amount' => round(
                    $invoiceTotal - (float) $invoice->paid_amount,
                    2
                ),
            ]);

            app(AuditService::class)->log(
                $item,
                'updated',
                $oldValues,
                $item->fresh()->only([
                    'quantity',
                    'unit_cost',
                    'discount_amount',
                    'tax_amount',
                    'total_amount',
                    'notes',
                ])
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice item updated successfully.',
                'data' => $invoice->fresh()->load(
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem'
                ),
            ]);
        });
    }

    public function addItem(Request $request, string $invoiceId)
    {
        $validated = $request->validate([
            'goods_receipt_item_id' => [
                'required',
                'uuid',
                'exists:goods_receipt_items,id',
            ],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $branchIds = $this->branchIds();

        return DB::transaction(function () use (
            $validated,
            $invoiceId,
            $branchIds
        ) {

            $invoice = SupplierInvoice::whereIn('branch_id', $branchIds)
                ->lockForUpdate()
                ->findOrFail($invoiceId);

            abort_unless(
                $invoice->status === 'draft',
                422,
                'Only draft invoices can be edited.'
            );

            abort_if(
                !$invoice->goods_receipt_id,
                422,
                'Supplier invoice is not linked to a goods receipt.'
            );

            $goodsReceipt = GoodsReceipt::where('id', $invoice->goods_receipt_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $goodsReceipt->status === 'posted',
                422,
                'Items can only be added from a posted goods receipt.'
            );

            $receiptItem = GoodsReceiptItem::where('id', $validated['goods_receipt_item_id'])
                ->where('goods_receipt_id', $goodsReceipt->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $receiptItem->is_removed,
                422,
                'Goods receipt item has been removed.'
            );

            $quantity = (float) $validated['quantity'];
            $unitCost = (float) $validated['unit_cost'];

            $discountAmount = round(
                (float) ($validated['discount_amount'] ?? 0),
                2
            );

            $taxAmount = round(
                (float) ($validated['tax_amount'] ?? 0),
                2
            );

            // Calculate quantities already invoiced in other invoices.
            $alreadyInvoicedQuantity = SupplierInvoiceItem::where(
                    'goods_receipt_item_id',
                    $receiptItem->id
                )
                ->where('is_removed', false)
                ->whereHas('supplierInvoice', function ($query) use ($invoice) {
                    $query->where('status', '!=', 'cancelled')
                        ->where('id', '!=', $invoice->id);
                })
                ->sum('quantity');

            // Include existing active items in the current draft invoice.
            $currentInvoiceQuantity = SupplierInvoiceItem::where(
                    'supplier_invoice_id',
                    $invoice->id
                )
                ->where('goods_receipt_item_id', $receiptItem->id)
                ->where('is_removed', false)
                ->sum('quantity');

            $remainingQuantity = (float) $receiptItem->received_quantity
                - (float) $alreadyInvoicedQuantity
                - (float) $currentInvoiceQuantity;

            abort_if(
                $quantity > $remainingQuantity,
                422,
                'Quantity exceeds the remaining uninvoiced GRN quantity.'
            );

            $grossAmount = round($quantity * $unitCost, 2);

            abort_if(
                $discountAmount > $grossAmount,
                422,
                'Discount cannot exceed the item gross amount.'
            );

            $totalAmount = round(
                $grossAmount - $discountAmount + $taxAmount,
                2
            );

            // Create invoice item using product and unit from GRN.
            $item = SupplierInvoiceItem::create([
                'supplier_invoice_id' => $invoice->id,
                'goods_receipt_item_id' => $receiptItem->id,
                'product_id' => $receiptItem->product_id,
                'unit_id' => $receiptItem->unit_id,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'notes' => $validated['notes'] ?? null,
                'is_removed' => false,
            ]);

            // Recalculate invoice totals.
            $activeItems = $invoice->items()
                ->where('is_removed', false)
                ->get();

            $subtotal = 0;
            $totalDiscount = 0;
            $totalTax = 0;
            $invoiceTotal = 0;

            foreach ($activeItems as $activeItem) {

                $subtotal += (float) $activeItem->quantity
                    * (float) $activeItem->unit_cost;

                $totalDiscount += (float) $activeItem->discount_amount;
                $totalTax += (float) $activeItem->tax_amount;
                $invoiceTotal += (float) $activeItem->total_amount;
            }

            $subtotal = round($subtotal, 2);
            $totalDiscount = round($totalDiscount, 2);
            $totalTax = round($totalTax, 2);
            $invoiceTotal = round($invoiceTotal, 2);

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $totalDiscount,
                'tax_amount' => $totalTax,
                'total_amount' => $invoiceTotal,
                'balance_amount' => round(
                    $invoiceTotal - (float) $invoice->paid_amount,
                    2
                ),
            ]);

            app(AuditService::class)->log(
                $item,
                'created',
                [],
                $item->toArray()
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice item added successfully.',
                'data' => $invoice->fresh()->load(
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem'
                ),
            ], 201);
        });
    }

    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'supplier_invoice_number' => [
                'nullable',
                'string',
                'max:255',
            ],
            'invoice_date' => [
                'sometimes',
                'required',
                'date',
            ],
            'due_date' => [
                'nullable',
                'date',
                'after_or_equal:invoice_date',
            ],
            'notes' => [
                'nullable',
                'string',
            ],
        ]);

        return DB::transaction(function () use ($validated, $id) {

            $branchIds = $this->branchIds();

            $invoice = SupplierInvoice::whereIn('branch_id', $branchIds)
                ->lockForUpdate()
                ->findOrFail($id);

            abort_unless(
                $invoice->status === 'draft',
                422,
                'Only draft invoices can be updated.'
            );

            $oldValues = $invoice->only(array_keys($validated));

            $invoice->update($validated);

            app(AuditService::class)->log(
                $invoice,
                'updated',
                $oldValues,
                $invoice->only(array_keys($validated)),
                'Supplier invoice draft updated.'
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice updated successfully.',
                'data' => $invoice->fresh()->load([
                    'supplier',
                    'branch',
                    'purchaseOrder',
                    'goodsReceipt',
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem',
                ]),
            ]);
        });
    }

    public function post(string $id)
    {
        return DB::transaction(function () use ($id) {

            $branchIds = $this->branchIds();

            $companyId = $this->companyId();

            $invoice = SupplierInvoice::where('id', $id)
                ->whereIn('branch_id', $branchIds)
                ->whereHas('branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->lockForUpdate()
                ->firstOrFail();

            // Branch access is checked separately below.
            if (!$invoice) {
                $invoice = SupplierInvoice::where('id', $id)
                    ->whereIn('branch_id', $branchIds)
                    ->whereHas('branch', function ($query) use ($companyId) {
                        $query->where('company_id', $companyId);
                    })
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            abort_unless(
                $invoice->status === 'draft',
                422,
                'Only draft supplier invoices can be posted.'
            );

            $items = $invoice->items()
                ->where('is_removed', false)
                ->lockForUpdate()
                ->get();

            abort_if($items->isEmpty(), 422, 'Supplier invoice has no active items.');

            $goodsReceipt = GoodsReceipt::where('id', $invoice->goods_receipt_id)
                ->whereHas('purchaseOrder', function ($query) use ($companyId) {
                    $query->whereHas('branch', function ($branchQuery) use ($companyId) {
                        $branchQuery->where('company_id', $companyId);
                    });
                })
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $goodsReceipt->status === 'posted',
                422,
                'Supplier invoice can only be posted against a posted goods receipt.'
            );

            // Revalidate GRN quantities and calculate original GRN valuation.
            $grnValue = 0;
            $subtotal = 0;
            $discountAmount = 0;
            $taxAmount = 0;
            $totalAmount = 0;

            foreach ($items as $item) {

                abort_if(
                    !$item->goods_receipt_item_id,
                    422,
                    'Every supplier invoice item must be linked to a goods receipt item.'
                );

                $receiptItem = GoodsReceiptItem::where('id', $item->goods_receipt_item_id)
                    ->where('goods_receipt_id', $goodsReceipt->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_if(
                    $receiptItem->is_removed,
                    422,
                    'A linked goods receipt item has been removed.'
                );

                abort_unless(
                    $receiptItem->product_id === $item->product_id &&
                    $receiptItem->unit_id === $item->unit_id,
                    422,
                    'Supplier invoice item does not match its goods receipt item.'
                );

                // Include other invoices' active items, but exclude this invoice.
                $alreadyInvoicedQuantity = SupplierInvoiceItem::where(
                        'goods_receipt_item_id',
                        $receiptItem->id
                    )
                    ->where('is_removed', false)
                    ->where('supplier_invoice_id', '!=', $invoice->id)
                    ->whereHas('supplierInvoice', function ($query) {
                        $query->where('status', '!=', 'cancelled');
                    })
                    ->sum('quantity');

                $remainingQuantity = (float) $receiptItem->received_quantity
                    - (float) $alreadyInvoicedQuantity;

                abort_if(
                    (float) $item->quantity > $remainingQuantity,
                    422,
                    "Invoiced quantity exceeds the remaining GRN quantity for product {$item->product_id}."
                );

                $quantity = (float) $item->quantity;
                $invoiceUnitCost = (float) $item->unit_cost;
                $grnUnitCost = (float) $receiptItem->unit_cost;

                $grossAmount = $quantity * $invoiceUnitCost;
                $itemDiscount = (float) $item->discount_amount;
                $itemTax = (float) $item->tax_amount;

                abort_if(
                    $itemDiscount > $grossAmount,
                    422,
                    'Item discount cannot exceed its gross amount.'
                );

                $subtotal += $grossAmount;
                $discountAmount += $itemDiscount;
                $taxAmount += $itemTax;

                $totalAmount += $grossAmount - $itemDiscount + $itemTax;

                // GRNI must be cleared using the original GRN valuation.
                $grnValue += $quantity * $grnUnitCost;
            }

            $subtotal = round($subtotal, 2);
            $discountAmount = round($discountAmount, 2);
            $taxAmount = round($taxAmount, 2);
            $totalAmount = round($totalAmount, 2);
            $grnValue = round($grnValue, 2);

            abort_if($totalAmount <= 0, 422, 'Supplier invoice total must be greater than zero.');

            // Net invoice goods value after discount, excluding recoverable tax.
            $invoiceGoodsValue = round($subtotal - $discountAmount, 2);

            // Positive = additional expense; negative = price gain/discount.
            $priceVariance = round($invoiceGoodsValue - $grnValue, 2);

            $invoiceDate = Carbon::parse($invoice->invoice_date)->toDateString();

            $fiscalYear = FiscalYear::where('company_id', $companyId)
                ->where('status', 'open')
                ->where('start_date', '<=', $invoiceDate)
                ->where('end_date', '>=', $invoiceDate)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $fiscalYear !== null,
                422,
                'No open fiscal year found for this supplier invoice date.'
            );

            $period = AccountingPeriod::where('fiscal_year_id', $fiscalYear->id)
                ->where('status', 'open')
                ->where('start_date', '<=', $invoiceDate)
                ->where('end_date', '>=', $invoiceDate)
                ->first();

            abort_unless(
                $period !== null,
                422,
                'No open accounting period found for this supplier invoice date.'
            );

            // Prevent duplicate journal entries for this supplier invoice.
            $sourceType = $invoice->getMorphClass();

            $existingEntry = JournalEntry::where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('source_id', $invoice->id)
                ->exists();

            abort_if(
                $existingEntry,
                422,
                'Accounting journal entry already exists for this supplier invoice.'
            );

            $accounts = ChartOfAccount::where('company_id', $companyId)
                ->whereIn('account_code', ['1140', '2111', '2160', '5290'])
                ->where('status', true)
                ->get()
                ->keyBy('account_code');

            foreach (['1140', '2111', '2160', '5290'] as $code) {
                abort_unless(
                    $accounts->has($code),
                    422,
                    "Required accounting account {$code} is missing or inactive."
                );
            }

            foreach (['1140', '2111', '2160'] as $code) {
                abort_unless(
                    $accounts[$code]->is_control_account,
                    422,
                    "Account {$code} must be configured as a control account."
                );
            }

            abort_if(
                $accounts['5290']->is_control_account,
                422,
                'Purchase Price Variance must not be a control account.'
            );

            // Generate journal entry number.
            $year = Carbon::parse($fiscalYear->start_date)->format('Y');
            $prefix = "JE-{$year}-";

            $lastSequence = DB::table('journal_entries')
                ->where('company_id', $companyId)
                ->where('entry_number', 'like', $prefix . '%')
                ->selectRaw("
                    COALESCE(
                        MAX(CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED)),
                        0
                    ) as max_sequence
                ")
                ->value('max_sequence');

            $entryNumber = $prefix . str_pad(
                ((int) $lastSequence) + 1,
                4,
                '0',
                STR_PAD_LEFT
            );

            $journalEntry = JournalEntry::create([
                'company_id' => $companyId,
                'branch_id' => $invoice->branch_id,
                'fiscal_year_id' => $fiscalYear->id,
                'accounting_period_id' => $period->id,
                'entry_number' => $entryNumber,
                'entry_date' => $invoiceDate,
                'reference_number' => $invoice->supplier_invoice_number
                    ?: $invoice->invoice_number,
                'description' => 'Supplier invoice posted.',
                'source_type' => $sourceType,
                'source_id' => $invoice->id,
                'status' => 'posted',
                'total_debit' => $totalAmount,
                'total_credit' => $totalAmount,
                'created_by' => auth()->id(),
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            $lines = [];
            $lineNumber = 1;

            // Debit: GRNI at original GRN valuation.
            if ($grnValue > 0) {
                $lines[] = [
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $accounts['2160']->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Clear goods received not invoiced.',
                    'debit' => $grnValue,
                    'credit' => 0,
                ];
            }

            // Debit or credit: Purchase Price Variance.
            if ($priceVariance > 0) {
                $lines[] = [
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $accounts['5290']->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Purchase price variance.',
                    'debit' => $priceVariance,
                    'credit' => 0,
                ];
            } elseif ($priceVariance < 0) {
                $lines[] = [
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $accounts['5290']->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Purchase price variance.',
                    'debit' => 0,
                    'credit' => abs($priceVariance),
                ];
            }

            // Debit: Recoverable input tax.
            if ($taxAmount > 0) {
                $lines[] = [
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $accounts['1140']->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Recoverable input tax on supplier invoice.',
                    'debit' => $taxAmount,
                    'credit' => 0,
                ];
            }

            // Credit: Supplier payable.
            $lines[] = [
                'journal_entry_id' => $journalEntry->id,
                'chart_of_account_id' => $accounts['2111']->id,
                'line_number' => $lineNumber,
                'description' => 'Supplier payable.',
                'debit' => 0,
                'credit' => $totalAmount,
            ];

            $totalDebit = round(array_sum(array_column($lines, 'debit')), 2);
            $totalCredit = round(array_sum(array_column($lines, 'credit')), 2);

            abort_if(
                $totalDebit !== $totalCredit,
                422,
                'Supplier invoice journal entry is not balanced.'
            );

            $journalEntry->lines()->createMany($lines);

            // Update invoice totals and status.
            $oldValues = $invoice->only([
                'status',
                'subtotal',
                'discount_amount',
                'tax_amount',
                'total_amount',
                'balance_amount',
            ]);

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'balance_amount' => round($totalAmount - (float) $invoice->paid_amount, 2),
                'status' => 'posted',
            ]);

            app(AuditService::class)->log(
                $invoice,
                'posted',
                $oldValues,
                [
                    'status' => 'posted',
                    'journal_entry_id' => $journalEntry->id,
                    'total_amount' => $totalAmount,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice posted successfully.',
                'data' => $invoice->fresh()->load([
                    'supplier',
                    'branch',
                    'purchaseOrder',
                    'goodsReceipt',
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem',
                ]),
                'journal_entry' => $journalEntry->load('lines'),
            ]);
        });
    }


    public function cancel(string $id)
    {
        return DB::transaction(function () use ($id) {

            $branchIds = $this->branchIds();

            $companyId = $this->companyId();

            $invoice = SupplierInvoice::where('id', $id)
                ->whereIn('branch_id', $branchIds)
                ->whereHas('branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                $invoice->status === 'cancelled',
                422,
                'Supplier invoice is already cancelled.'
            );

            abort_unless(
                in_array($invoice->status, ['draft', 'posted'], true),
                422,
                'Only draft or unpaid posted invoices can be cancelled.'
            );

            abort_if(
                (float) $invoice->paid_amount > 0,
                422,
                'Supplier invoice with payments cannot be cancelled.'
            );

            $oldValues = $invoice->only([
                'status',
                'paid_amount',
                'balance_amount',
            ]);

            $reversalEntry = null;

            // Draft invoice: no accounting reversal required.
            if ($invoice->status === 'posted') {

                $sourceType = $invoice->getMorphClass();

                // Find the original posted journal entry.
                $originalEntry = JournalEntry::where('company_id', $companyId)
                    ->where('source_type', $sourceType)
                    ->where('source_id', $invoice->id)
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $originalEntry !== null,
                    422,
                    'Original accounting journal entry not found.'
                );

                abort_unless(
                    $originalEntry->status === 'posted',
                    422,
                    'Original journal entry is not posted.'
                );

                $originalLines = $originalEntry->lines()
                    ->lockForUpdate()
                    ->get();

                abort_if(
                    $originalLines->isEmpty(),
                    422,
                    'Original journal entry has no lines.'
                );

                // Prevent duplicate reversal.
                $reversalSourceType = $originalEntry->getMorphClass();

                $existingReversal = JournalEntry::where('company_id', $companyId)
                    ->where('source_type', $reversalSourceType)
                    ->where('source_id', $originalEntry->id)
                    ->exists();

                abort_if(
                    $existingReversal,
                    422,
                    'Reversal journal entry already exists.'
                );

                // Use cancellation date for the reversal.
                $reversalDate = now()->toDateString();

                $fiscalYear = FiscalYear::where('company_id', $companyId)
                    ->where('status', 'open')
                    ->where('start_date', '<=', $reversalDate)
                    ->where('end_date', '>=', $reversalDate)
                    ->lockForUpdate()
                    ->first();

                abort_unless(
                    $fiscalYear !== null,
                    422,
                    'No open fiscal year found for cancellation date.'
                );

                $period = AccountingPeriod::where('fiscal_year_id', $fiscalYear->id)
                    ->where('status', 'open')
                    ->where('start_date', '<=', $reversalDate)
                    ->where('end_date', '>=', $reversalDate)
                    ->first();

                abort_unless(
                    $period !== null,
                    422,
                    'No open accounting period found for cancellation date.'
                );

                // Generate reversal journal entry number.
                $year = Carbon::parse($fiscalYear->start_date)->format('Y');
                $prefix = "JE-{$year}-";

                $lastSequence = DB::table('journal_entries')
                    ->where('company_id', $companyId)
                    ->where('entry_number', 'like', $prefix . '%')
                    ->selectRaw("
                        COALESCE(
                            MAX(CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED)),
                            0
                        ) as max_sequence
                    ")
                    ->value('max_sequence');

                $entryNumber = $prefix . str_pad(
                    ((int) $lastSequence) + 1,
                    4,
                    '0',
                    STR_PAD_LEFT
                );

                // Calculate reversed totals.
                $reversalDebit = round(
                    (float) $originalEntry->total_credit,
                    2
                );

                $reversalCredit = round(
                    (float) $originalEntry->total_debit,
                    2
                );

                $reversalEntry = JournalEntry::create([
                    'company_id' => $companyId,
                    'branch_id' => $originalEntry->branch_id,
                    'fiscal_year_id' => $fiscalYear->id,
                    'accounting_period_id' => $period->id,
                    'entry_number' => $entryNumber,
                    'entry_date' => $reversalDate,
                    'reference_number' => $originalEntry->entry_number,
                    'description' => 'Reversal of supplier invoice journal entry.',
                    'source_type' => $reversalSourceType,
                    'source_id' => $originalEntry->id,
                    'status' => 'posted',
                    'total_debit' => $reversalDebit,
                    'total_credit' => $reversalCredit,
                    'created_by' => auth()->id(),
                    'posted_by' => auth()->id(),
                    'posted_at' => now(),
                ]);

                // Reverse every original journal entry line.
                $reversalLines = [];
                $lineNumber = 1;

                foreach ($originalLines as $line) {
                    $reversalLines[] = [
                        'journal_entry_id' => $reversalEntry->id,
                        'chart_of_account_id' => $line->chart_of_account_id,
                        'line_number' => $lineNumber++,
                        'description' => 'Reversal: ' . $line->description,
                        'debit' => $line->credit,
                        'credit' => $line->debit,
                    ];
                }

                $actualDebit = round(
                    array_sum(array_column($reversalLines, 'debit')),
                    2
                );

                $actualCredit = round(
                    array_sum(array_column($reversalLines, 'credit')),
                    2
                );

                abort_if(
                    abs($actualDebit - $actualCredit) > 0.01,
                    422,
                    'Reversal journal entry is not balanced.'
                );

                $reversalEntry->lines()->createMany($reversalLines);

                app(AuditService::class)->log(
                    $reversalEntry,
                    'posted',
                    [],
                    [
                        'status' => 'posted',
                        'entry_number' => $reversalEntry->entry_number,
                        'original_journal_entry_id' => $originalEntry->id,
                        'source_type' => $reversalEntry->source_type,
                        'source_id' => $reversalEntry->source_id,
                        'total_debit' => $reversalDebit,
                        'total_credit' => $reversalCredit,
                    ]
                );
            }

            // Cancel invoice after successful reversal.
            $oldStatus = $invoice->status;

            $invoice->update([
                'status' => 'cancelled',
                'balance_amount' => 0,
            ]);

            $this->recordStatusHistory(
                $invoice,
                $oldStatus,
                'cancelled',
                'Supplier invoice cancelled.'
            );

            app(AuditService::class)->log(
                $invoice,
                'cancelled',
                $oldValues,
                [
                    'status' => 'cancelled',
                    'reversal_journal_entry_id' => $reversalEntry?->id,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice cancelled successfully.',
                'data' => $invoice->fresh()->load([
                    'supplier',
                    'branch',
                    'purchaseOrder',
                    'goodsReceipt',
                    'items.product',
                    'items.unit',
                    'items.goodsReceiptItem',
                ]),
                'reversal_journal_entry' => $reversalEntry?->load('lines'),
            ]);
        });
    }

    public function print(string $id)
    {
        $branchIds = $this->branchIds();

        $invoice = SupplierInvoice::with([
            'supplier',
            'branch',
            'purchaseOrder',
            'goodsReceipt',
            'items.product',
            'items.unit',
            'items.goodsReceiptItem',
        ])
            ->whereIn('branch_id', $branchIds)
            ->findOrFail($id);

        abort_if($invoice->status === 'cancelled', 422, 'Cancelled supplier invoice cannot be printed.');

        return response()->json([
            'success' => true,
            'data' => $invoice,
        ]);
    }
}
