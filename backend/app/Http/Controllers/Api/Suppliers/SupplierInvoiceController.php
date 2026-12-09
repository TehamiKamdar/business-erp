<?php

namespace App\Http\Controllers\Api\Suppliers;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierInvoiceController extends Controller
{
    public function index(Request $request)
    {
        $branchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique();

        abort_if($companyIds->count() !== 1, 403, 'Company context not found.');

        $query = SupplierInvoice::query()
            ->with([
                'supplier:id,name,supplier_code',
                'branch:id,name',
                'purchaseOrder:id,order_number',
                'goodsReceipt:id,receipt_number',
            ])
            ->whereIn('branch_id', $branchIds)
            ->whereHas('supplier', function ($q) use ($companyIds) {
                $q->where('company_id', $companyIds->first());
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

            $companyIds = auth()->user()
                ->branches()
                ->pluck('company_id')
                ->unique()
                ->values();

            abort_if(
                $companyIds->count() !== 1,
                403,
                'Company context not found.'
            );

            $companyId = $companyIds->first();

            $goodsReceipt = GoodsReceipt::whereHas(
                'purchaseOrder.branch',
                function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                }
            )
                ->lockForUpdate()
                ->findOrFail($validated['goods_receipt_id']);

            $branchAccess = auth()->user()
                ->branches()
                ->where('branches.id', $goodsReceipt->purchaseOrder->branch_id)
                ->exists();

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
        $branchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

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

        return response()->json([
            'success' => true,
            'data' => $invoice,
        ]);
    }

    public function removeItem(string $invoiceId, string $itemId)
    {
        $branchIds = auth()->user()->branches()->pluck('branches.id');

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

            $invoice->update([
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'balance_amount' => $totalAmount - (float) $invoice->paid_amount,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Supplier invoice item removed successfully.',
                'data' => $invoice->fresh()->load('items.product', 'items.unit'),
            ]);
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

            $branchIds = auth()->user()
                ->branches()
                ->pluck('branches.id');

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
}
