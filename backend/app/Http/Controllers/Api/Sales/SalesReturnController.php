<?php

namespace App\Http\Controllers\Api\Sales;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\InventoryBatch;
use App\Models\InventoryBatchAllocation;
use App\Models\InventoryBatchReturnAllocation;
use App\Models\Warehouse;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesReturnController extends Controller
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

    private function generateCreditNoteNumber(
        string $branchId,
        string $creditNoteDate
    ): string {
        $year = Carbon::parse($creditNoteDate)->format('Y');

        $prefix = "SCN-{$year}-";

        $lastCreditNote = SalesCreditNote::query()
            ->where('branch_id', $branchId)
            ->where('credit_note_number', 'like', $prefix . '%')
            ->orderByDesc('credit_note_number')
            ->value('credit_note_number');

        $sequence = 1;

        if (
            $lastCreditNote &&
            preg_match('/^SCN-\d{4}-(\d+)$/', $lastCreditNote, $matches)
        ) {
            $sequence = ((int) $matches[1]) + 1;
        }

        do {
            $creditNoteNumber = $prefix . str_pad(
                (string) $sequence,
                4,
                '0',
                STR_PAD_LEFT
            );

            $exists = SalesCreditNote::query()
                ->where('branch_id', $branchId)
                ->where('credit_note_number', $creditNoteNumber)
                ->exists();

            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $creditNoteNumber;
    }

    private function createCreditNote(
        SalesReturn $salesReturn,
        SalesInvoice $salesInvoice
    ): SalesCreditNote {

        $salesReturn->loadMissing('items');

        $subtotal = 0;
        $discountAmount = 0;
        $taxAmount = 0;
        $totalAmount = 0;

        $preparedItems = [];

        foreach ($salesReturn->items as $returnItem) {

            $lineSubtotal = round(
                (float) $returnItem->quantity *
                (float) $returnItem->unit_price,
                2
            );

            $lineDiscount = (float) $returnItem->discount_amount;
            $lineTax = (float) $returnItem->tax_amount;
            $lineTotal = round(
                $lineSubtotal - $lineDiscount + $lineTax,
                2
            );

            $preparedItems[] = [
                'sales_return_item_id' => $returnItem->id,
                'product_id' => $returnItem->product_id,
                'unit_id' => $returnItem->unit_id,
                'quantity' => $returnItem->quantity,
                'conversion_factor' => $returnItem->conversion_factor,
                'base_quantity' => $returnItem->base_quantity,
                'unit_price' => $returnItem->unit_price,
                'discount_amount' => $lineDiscount,
                'tax_amount' => $lineTax,
                'total_amount' => $lineTotal,
                'description' => $returnItem->reason,
            ];

            $subtotal += $lineSubtotal;
            $discountAmount += $lineDiscount;
            $taxAmount += $lineTax;
            $totalAmount += $lineTotal;
        }

        $subtotal = round($subtotal, 2);
        $discountAmount = round($discountAmount, 2);
        $taxAmount = round($taxAmount, 2);
        $totalAmount = round($totalAmount, 2);

        $creditNote = SalesCreditNote::create([
            'sales_return_id' => $salesReturn->id,
            'sales_invoice_id' => $salesInvoice->id,
            'customer_id' => $salesReturn->customer_id,
            'branch_id' => $salesReturn->branch_id,
            'credit_note_number' => $this->generateCreditNoteNumber(
                $salesReturn->branch_id,
                Carbon::parse($salesReturn->return_date)->toDateString()
            ),
            'credit_note_date' => Carbon::parse($salesReturn->return_date)->toDateString(),
            'status' => 'draft',
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
            'applied_amount' => 0,
            'refunded_amount' => 0,
            'remaining_amount' => $totalAmount,
            'notes' => $salesReturn->notes,
            'created_by' => auth()->id(),
        ]);

        foreach ($preparedItems as $itemData) {
            $creditNote->items()->create($itemData);
        }

        return $creditNote;
    }

    private function restoreFifoForReturnItem(
        SalesReturnItem $returnItem,
        string $warehouseId
    ): float {

        $invoiceItem = SalesInvoiceItem::with('deliveryItem')
            ->findOrFail($returnItem->sales_invoice_item_id);

        $deliveryItem = $invoiceItem->deliveryItem;

        if (!$deliveryItem) {
            abort(422, 'Original delivery item not found.');
        }

        $remainingToRestore = (float) $returnItem->base_quantity;
        $totalCogsReversal = 0;

        // Original FIFO allocations, in allocation order.
        $allocations = InventoryBatchAllocation::query()
            ->where('delivery_item_id', $deliveryItem->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($allocations as $allocation) {

            if ($remainingToRestore <= 0) {
                break;
            }

            $availableToReturn = round(
                (float) $allocation->allocated_quantity
                - (float) $allocation->returned_quantity,
                8
            );

            if ($availableToReturn <= 0) {
                continue;
            }

            $quantityToRestore = min(
                $availableToReturn,
                $remainingToRestore
            );

            $batch = InventoryBatch::query()
                ->whereKey($allocation->inventory_batch_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $batch->warehouse_id !== $warehouseId ||
                $batch->product_id !== $returnItem->product_id
            ) {
                abort(422, 'Original FIFO batch does not match the return warehouse or product.');
            }

            $oldBatchValues = $batch->getAttributes();
            $oldAllocationValues = $allocation->getAttributes();

            // Restore original inventory batch.
            $batch->remaining_quantity = round(
                (float) $batch->remaining_quantity + $quantityToRestore,
                8
            );

            $batch->save();

            $this->auditService->log(
                $batch,
                'updated',
                $oldBatchValues,
                $batch->getChanges(),
                'FIFO batch quantity restored through sales return.'
            );

            // Mark quantity as returned against original allocation.
            $allocation->returned_quantity = round(
                (float) $allocation->returned_quantity + $quantityToRestore,
                8
            );

            $allocation->save();

            $this->auditService->log(
                $allocation,
                'updated',
                $oldAllocationValues,
                $allocation->getChanges(),
                'FIFO allocation marked as returned through sales return.'
            );

            // Maintain exact traceability of returned FIFO quantity.
            $returnAllocation = InventoryBatchReturnAllocation::create([
                'inventory_batch_allocation_id' => $allocation->id,
                'sales_return_item_id' => $returnItem->id,
                'returned_quantity' => $quantityToRestore,
                'unit_cost' => $allocation->unit_cost,
            ]);

            $this->auditService->log(
                $returnAllocation,
                'created',
                [],
                $returnAllocation->getAttributes(),
                'FIFO batch return allocation created.'
            );

            $totalCogsReversal += (
                $quantityToRestore * (float) $allocation->unit_cost
            );

            $remainingToRestore = round(
                $remainingToRestore - $quantityToRestore,
                8
            );
        }

        if ($remainingToRestore > 0) {
            abort(
                422,
                'Insufficient unreturned FIFO allocation quantity for this sales return item.'
            );
        }

        return round($totalCogsReversal, 2);
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);

        $query = SalesReturn::query()
            ->where('branch_id', $branch->id)
            ->with([
                'customer',
                'branch',
                'warehouse',
                'salesInvoice',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.salesInvoiceItem',
            ]);

        $query->when($request->status, function ($q, $status) {
            $q->where('status', $status);
        });

        $query->when($request->customer_id, function ($q, $customerId) {
            $q->where('customer_id', $customerId);
        });

        $query->when($request->warehouse_id, function ($q, $warehouseId) {
            $q->where('warehouse_id', $warehouseId);
        });

        $query->when($request->from_date, function ($q, $date) {
            $q->whereDate('return_date', '>=', $date);
        });

        $query->when($request->to_date, function ($q, $date) {
            $q->whereDate('return_date', '<=', $date);
        });

        $query->when($request->search, function ($q, $search) {
            $q->where(function ($subQuery) use ($search) {
                $subQuery->where('return_number', 'like', "%{$search}%")
                    ->orWhereHas('salesInvoice', function ($invoiceQuery) use ($search) {
                        $invoiceQuery->where('invoice_number', 'like', "%{$search}%");
                    })
                    ->orWhereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->where('name', 'like', "%{$search}%");
                    });
            });
        });

        $salesReturns = $query
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return response()->json($salesReturns);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);

        $validated = $request->validate([
            'sales_invoice_id' => 'required|uuid|exists:sales_invoices,id',
            'warehouse_id' => 'required|uuid|exists:warehouses,id',
            'return_number' => 'required|string|max:255',
            'return_date' => 'required|date',
            'reason' => 'nullable|string',
            'notes' => 'nullable|string',

            'items' => 'required|array|min:1',
            'items.*.sales_invoice_item_id' => 'required|uuid|distinct|exists:sales_invoice_items,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.reason' => 'nullable|string',
        ]);

        return DB::transaction(function () use ($validated, $branch) {

            // 1. Lock and validate the original invoice.
            $salesInvoice = SalesInvoice::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($validated['sales_invoice_id']);

            if ($salesInvoice->status !== 'posted') {
                abort(422, 'Sales return can only be created against a posted sales invoice.');
            }

            // 2. Validate warehouse belongs to active branch.
            $warehouse = Warehouse::where('branch_id', $branch->id)
                ->where('status', 'active')
                ->findOrFail($validated['warehouse_id']);

            // 3. Validate return number uniqueness within warehouse.
            $exists = SalesReturn::where('warehouse_id', $warehouse->id)
                ->where('return_number', $validated['return_number'])
                ->exists();

            if ($exists) {
                abort(422, 'Return number already exists in this warehouse.');
            }

            // 4. Lock invoice items.
            $invoiceItems = SalesInvoiceItem::where(
                'sales_invoice_id',
                $salesInvoice->id
            )
                ->whereIn(
                    'id',
                    collect($validated['items'])
                        ->pluck('sales_invoice_item_id')
                )
                ->with('deliveryItem.delivery')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($invoiceItems->count() !== count($validated['items'])) {
                abort(422, 'One or more invoice items are invalid.');
            }

            // 5. Create return header.
            $salesReturn = SalesReturn::create([
                'customer_id' => $salesInvoice->customer_id,
                'branch_id' => $branch->id,
                'warehouse_id' => $warehouse->id,
                'sales_invoice_id' => $salesInvoice->id,
                'return_number' => $validated['return_number'],
                'return_date' => $validated['return_date'],
                'status' => 'draft',
                'reason' => $validated['reason'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $totalAmount = 0;

            // 6. Create return items.
            foreach ($validated['items'] as $itemData) {
                $invoiceItem = $invoiceItems->get(
                    $itemData['sales_invoice_item_id']
                );
                
                $deliveryItem = $invoiceItem->deliveryItem;

                if (!$deliveryItem) {
                    abort(422, 'Sales invoice item is not linked to a delivery.');
                }

                $delivery = $deliveryItem->delivery;

                if (!$delivery || $delivery->status !== 'dispatched') {
                    abort(422, 'Sales return requires a dispatched delivery.');
                }

                if ($delivery->warehouse_id !== $warehouse->id) {
                    abort(
                        422,
                        'Sales return must use the original delivery warehouse.'
                    );
                }

                $returnQuantity = (float) $itemData['quantity'];
                $invoiceQuantity = (float) $invoiceItem->quantity;

                if ($returnQuantity > $invoiceQuantity) {
                    abort(
                        422,
                        "Return quantity exceeds invoice quantity for product {$invoiceItem->product_id}."
                    );
                }

                // Calculate quantities already reserved or returned.
                $previouslyReturned = SalesReturnItem::where(
                    'sales_invoice_item_id',
                    $invoiceItem->id
                )
                    ->whereHas('salesReturn', function ($query) use ($salesReturn) {
                        $query->whereIn('status', [
                            'draft',
                            'approved',
                            'posted',
                        ])->where('id', '!=', $salesReturn->id);
                    })
                    ->sum('quantity');

                $remainingQuantity = $invoiceQuantity - (float) $previouslyReturned;

                if ($returnQuantity > $remainingQuantity) {
                    abort(
                        422,
                        "Return quantity exceeds remaining returnable quantity for product {$invoiceItem->product_id}."
                    );
                }

                // Use original invoice conversion factor.
                $conversionFactor = (float) $invoiceItem->conversion_factor;

                if ($conversionFactor <= 0) {
                    abort(422, 'Invalid conversion factor in sales invoice item.');
                }

                $baseQuantity = $returnQuantity * $conversionFactor;

                // Calculate proportional discount and tax.
                $discountAmount = round(
                    ((float) $invoiceItem->discount_amount / $invoiceQuantity)
                    * $returnQuantity,
                    2
                );

                $taxAmount = round(
                    ((float) $invoiceItem->tax_amount / $invoiceQuantity)
                    * $returnQuantity,
                    2
                );

                $grossAmount = round(
                    $returnQuantity * (float) $invoiceItem->unit_price,
                    2
                );

                $itemTotal = round(
                    $grossAmount - $discountAmount + $taxAmount,
                    2
                );

                if ($itemTotal < 0) {
                    abort(422, 'Invalid sales return item amount.');
                }

                SalesReturnItem::create([
                    'sales_return_id' => $salesReturn->id,
                    'sales_invoice_item_id' => $invoiceItem->id,
                    'product_id' => $invoiceItem->product_id,
                    'unit_id' => $invoiceItem->unit_id,
                    'quantity' => $returnQuantity,
                    'conversion_factor' => $conversionFactor,
                    'base_quantity' => $baseQuantity,
                    'unit_price' => $invoiceItem->unit_price,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => $taxAmount,
                    'total_amount' => $itemTotal,
                    'reason' => $itemData['reason'] ?? null,
                ]);

                $totalAmount += $itemTotal;
            }

            // 7. Update return total.
            $salesReturn->update([
                'total_amount' => round($totalAmount, 2),
            ]);

            return response()->json([
                'message' => 'Sales return created successfully.',
                'sales_return' => $salesReturn->load([
                    'customer',
                    'branch',
                    'warehouse',
                    'salesInvoice',
                    'items.product',
                    'items.unit',
                    'items.salesInvoiceItem',
                ]),
            ], 201);
        });
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $salesReturn = SalesReturn::where('branch_id', $branch->id)
            ->with([
                'customer',
                'branch',
                'warehouse',
                'salesInvoice',
                'creator',
                'approver',
                'items.product',
                'items.unit',
                'items.salesInvoiceItem',
            ])
            ->findOrFail($id);

        return response()->json([
            'sales_return' => $salesReturn,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $validated = $request->validate([
            'warehouse_id' => 'required|uuid|exists:warehouses,id',
            'return_number' => 'required|string|max:255',
            'return_date' => 'required|date',
            'reason' => 'nullable|string',
            'notes' => 'nullable|string',

            'items' => 'required|array|min:1',
            'items.*.sales_invoice_item_id' => 'required|uuid|distinct|exists:sales_invoice_items,id',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.reason' => 'nullable|string',
        ]);

        return DB::transaction(function () use ($validated, $branch, $id) {

            // 1. Lock return.
            $salesReturn = SalesReturn::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($salesReturn->status !== 'draft') {
                abort(422, 'Only draft sales returns can be updated.');
            }

            // 2. Lock original invoice.
            $salesInvoice = SalesInvoice::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($salesReturn->sales_invoice_id);

            if ($salesInvoice->status !== 'posted') {
                abort(422, 'Original sales invoice is not posted.');
            }

            // 3. Validate warehouse.
            $warehouse = Warehouse::where('branch_id', $branch->id)
                ->where('status', 'active')
                ->findOrFail($validated['warehouse_id']);

            // 4. Validate return number uniqueness.
            $numberExists = SalesReturn::where('warehouse_id', $warehouse->id)
                ->where('return_number', $validated['return_number'])
                ->where('id', '!=', $salesReturn->id)
                ->exists();

            if ($numberExists) {
                abort(422, 'Return number already exists in this warehouse.');
            }

            // 5. Lock selected invoice items.
            $invoiceItems = SalesInvoiceItem::where(
                'sales_invoice_id',
                $salesInvoice->id
            )
                ->whereIn(
                    'id',
                    collect($validated['items'])
                        ->pluck('sales_invoice_item_id')
                )
                ->with('deliveryItem.delivery')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($invoiceItems->count() !== count($validated['items'])) {
                abort(422, 'One or more invoice items are invalid.');
            }

            // 6. Update return header.
            $salesReturn->update([
                'warehouse_id' => $warehouse->id,
                'return_number' => $validated['return_number'],
                'return_date' => $validated['return_date'],
                'reason' => $validated['reason'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            // 7. Remove old draft items.
            $salesReturn->items()->delete();

            $totalAmount = 0;

            // 8. Recreate validated items.
            foreach ($validated['items'] as $itemData) {

                $invoiceItem = $invoiceItems->get(
                    $itemData['sales_invoice_item_id']
                );

                $deliveryItem = $invoiceItem->deliveryItem;

                if (!$deliveryItem) {
                    abort(422, 'Sales invoice item is not linked to a delivery.');
                }

                $delivery = $deliveryItem->delivery;

                if (!$delivery || $delivery->status !== 'dispatched') {
                    abort(422, 'Sales return requires a dispatched delivery.');
                }

                if ($delivery->warehouse_id !== $warehouse->id) {
                    abort(
                        422,
                        'Sales return must use the original delivery warehouse.'
                    );
                }

                $returnQuantity = (float) $itemData['quantity'];
                $invoiceQuantity = (float) $invoiceItem->quantity;

                if ($invoiceQuantity <= 0) {
                    abort(422, 'Invalid original invoice item quantity.');
                }

                $previouslyReturned = SalesReturnItem::where(
                    'sales_invoice_item_id',
                    $invoiceItem->id
                )
                    ->whereHas('salesReturn', function ($query) use ($salesReturn) {
                        $query->whereIn('status', [
                            'draft',
                            'approved',
                            'posted',
                        ])->where('id', '!=', $salesReturn->id);
                    })
                    ->sum('quantity');

                $remainingQuantity = $invoiceQuantity - (float) $previouslyReturned;

                if ($returnQuantity > $remainingQuantity) {
                    abort(
                        422,
                        "Return quantity exceeds remaining returnable quantity for product {$invoiceItem->product_id}."
                    );
                }

                $conversionFactor = (float) $invoiceItem->conversion_factor;

                if ($conversionFactor <= 0) {
                    abort(422, 'Invalid conversion factor in sales invoice item.');
                }

                $baseQuantity = $returnQuantity * $conversionFactor;

                $discountAmount = round(
                    ((float) $invoiceItem->discount_amount / $invoiceQuantity)
                    * $returnQuantity,
                    2
                );

                $taxAmount = round(
                    ((float) $invoiceItem->tax_amount / $invoiceQuantity)
                    * $returnQuantity,
                    2
                );

                $grossAmount = round(
                    $returnQuantity * (float) $invoiceItem->unit_price,
                    2
                );

                $itemTotal = round(
                    $grossAmount - $discountAmount + $taxAmount,
                    2
                );

                if ($itemTotal < 0) {
                    abort(422, 'Invalid sales return item amount.');
                }

                $salesReturn->items()->create([
                    'sales_invoice_item_id' => $invoiceItem->id,
                    'product_id' => $invoiceItem->product_id,
                    'unit_id' => $invoiceItem->unit_id,
                    'quantity' => $returnQuantity,
                    'conversion_factor' => $conversionFactor,
                    'base_quantity' => $baseQuantity,
                    'unit_price' => $invoiceItem->unit_price,
                    'discount_amount' => $discountAmount,
                    'tax_amount' => $taxAmount,
                    'total_amount' => $itemTotal,
                    'reason' => $itemData['reason'] ?? null,
                ]);

                $totalAmount += $itemTotal;
            }

            // 9. Update total.
            $salesReturn->update([
                'total_amount' => round($totalAmount, 2),
            ]);

            return response()->json([
                'message' => 'Sales return updated successfully.',
                'sales_return' => $salesReturn->fresh()->load([
                    'customer',
                    'branch',
                    'warehouse',
                    'salesInvoice',
                    'items.product',
                    'items.unit',
                    'items.salesInvoiceItem',
                ]),
            ]);
        });
    }

    public function approve(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        return DB::transaction(function () use ($branch, $id) {

            $salesReturn = SalesReturn::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($salesReturn->status !== 'draft') {
                abort(422, 'Only draft sales returns can be approved.');
            }

            $salesInvoice = SalesInvoice::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($salesReturn->sales_invoice_id);

            if ($salesInvoice->status !== 'posted') {
                abort(422, 'Original sales invoice must be posted.');
            }

            $returnItems = $salesReturn->items()
                ->lockForUpdate()
                ->get();

            if ($returnItems->isEmpty()) {
                abort(422, 'Sales return must contain at least one item.');
            }

            foreach ($returnItems as $returnItem) {

                $invoiceItem = SalesInvoiceItem::where(
                    'sales_invoice_id',
                    $salesInvoice->id
                )
                    ->lockForUpdate()
                    ->findOrFail($returnItem->sales_invoice_item_id);

                $previouslyReturned = SalesReturnItem::where(
                    'sales_invoice_item_id',
                    $invoiceItem->id
                )
                    ->whereHas('salesReturn', function ($query) use ($salesReturn) {
                        $query->whereIn('status', [
                            'draft',
                            'approved',
                            'posted',
                        ])->where('id', '!=', $salesReturn->id);
                    })
                    ->sum('quantity');

                $remainingQuantity = (float) $invoiceItem->quantity
                    - (float) $previouslyReturned;

                if ((float) $returnItem->quantity > $remainingQuantity) {
                    abort(
                        422,
                        "Returnable quantity exceeded for product {$invoiceItem->product_id}."
                    );
                }
            }

            $oldValues = $salesReturn->only([
                'status',
                'approved_by',
                'approved_at',
            ]);

            $salesReturn->update([
                'status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            $this->auditService->log(
                $salesReturn,
                'approved',
                $oldValues,
                $salesReturn->only([
                    'status',
                    'approved_by',
                    'approved_at',
                ])
            );

            return response()->json([
                'message' => 'Sales return approved successfully.',
                'sales_return' => $salesReturn->fresh()->load([
                    'customer',
                    'warehouse',
                    'salesInvoice',
                    'items.product',
                    'items.unit',
                ]),
            ]);
        });
    }

    public function post(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        return DB::transaction(function () use ($branch, $companyId, $id) {

            $salesReturn = SalesReturn::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($salesReturn->status !== 'approved') {
                abort(422, 'Only approved sales returns can be posted.');
            }

            if ($salesReturn->creditNote()->exists()) {
                abort(422, 'A credit note already exists for this sales return.');
            }

            $salesInvoice = SalesInvoice::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($salesReturn->sales_invoice_id);

            if ($salesInvoice->status !== 'posted') {
                abort(422, 'Original sales invoice must be posted.');
            }

            $returnItems = $salesReturn->items()
                ->lockForUpdate()
                ->get();

            if ($returnItems->isEmpty()) {
                abort(422, 'Sales return must contain at least one item.');
            }

            $warehouse = Warehouse::where('branch_id', $branch->id)
                ->findOrFail($salesReturn->warehouse_id);

            $totalCogsReversal = 0;

            foreach ($returnItems as $returnItem) {

                $invoiceItem = SalesInvoiceItem::where(
                    'sales_invoice_id',
                    $salesInvoice->id
                )
                    ->lockForUpdate()
                    ->findOrFail($returnItem->sales_invoice_item_id);

                $totalReturnedQuantity = SalesReturnItem::where(
                    'sales_invoice_item_id',
                    $invoiceItem->id
                )
                    ->whereHas('salesReturn', function ($query) {
                        $query->whereIn('status', [
                            'draft',
                            'approved',
                            'posted',
                        ]);
                    })
                    ->sum('quantity');

                if (
                    round((float) $totalReturnedQuantity, 8) >
                    round((float) $invoiceItem->quantity, 8)
                ) {
                    abort(422, 'Total sales return quantity exceeds the original invoice quantity.');
                }

                $deliveryItem = $invoiceItem->deliveryItem;

                if (!$deliveryItem) {
                    abort(422, 'Original delivery item not found.');
                }

                $delivery = $deliveryItem->delivery;

                if (
                    !$delivery ||
                    $delivery->status !== 'dispatched' ||
                    $delivery->warehouse_id !== $warehouse->id
                ) {
                    abort(422, 'Original dispatched delivery warehouse does not match.');
                }

                // Lock the existing stock balance.
                $stockBalance = StockBalance::where(
                    'warehouse_id',
                    $warehouse->id
                )
                    ->where('product_id', $returnItem->product_id)
                    ->lockForUpdate()
                    ->first();

                if (!$stockBalance) {
                    abort(422, 'Stock balance record not found.');
                }

                $oldStockValues = $stockBalance->getAttributes();

                $newOnHandQuantity = round(
                    (float) $stockBalance->on_hand_quantity
                    + (float) $returnItem->base_quantity,
                    8
                );

                $stockBalance->update([
                    'on_hand_quantity' => $newOnHandQuantity,
                ]);

                $this->auditService->log(
                    $stockBalance,
                    'updated',
                    $oldStockValues,
                    $stockBalance->getChanges(),
                    'Stock restored through sales return.'
                );

                // Create stock movement.
                $movement = new StockMovement();

                $movement->forceFill([
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $returnItem->product_id,
                    'unit_id' => $returnItem->unit_id,
                    'movement_type' => 'sales_return',
                    'direction' => 'in',
                    'quantity' => $returnItem->quantity,
                    'conversion_factor' => $returnItem->conversion_factor,
                    'base_quantity' => $returnItem->base_quantity,
                    'balance_after' => $newOnHandQuantity,
                    'reference_type' => $salesReturn->getMorphClass(),
                    'reference_id' => $salesReturn->id,
                    'notes' => $returnItem->reason
                        ?? 'Stock returned through sales return.',
                    'created_by' => auth()->id(),
                    'created_at' => now(),
                ]);

                $movement->save();

                $this->auditService->log(
                    $movement,
                    'created',
                    [],
                    $movement->getAttributes(),
                    'Sales return stock movement created.'
                );

                // Restore the original FIFO batches.
                $totalCogsReversal += $this->restoreFifoForReturnItem(
                    $returnItem,
                    $warehouse->id
                );
            }

            $totalCogsReversal = round($totalCogsReversal, 2);

            // Create the financial credit note.
            $creditNote = $this->createCreditNote(
                $salesReturn,
                $salesInvoice
            );

            // Credit note accounts.
            $accounts = ChartOfAccount::where('company_id', $companyId)
                ->whereIn('code', ['4200', '4300', '2120', '1121', '1131', '5100'])
                ->where('status', true)
                ->get()
                ->keyBy('code');

            foreach (['4200', '1121'] as $code) {
                if (!$accounts->has($code)) {
                    abort(422, "Required chart of account {$code} not found.");
                }
            }

            $subtotal = (float) $creditNote->subtotal;
            $discountAmount = (float) $creditNote->discount_amount;
            $taxAmount = (float) $creditNote->tax_amount;
            $totalAmount = (float) $creditNote->total_amount;

            if ($totalAmount <= 0 || $subtotal <= 0) {
                abort(422, 'Credit note amount must be greater than zero.');
            }

            $creditNoteLines = [
                [
                    'chart_of_account_id' => $accounts->get('4200')->id,
                    'description' => 'Sales returns and allowances.',
                    'debit' => $subtotal,
                    'credit' => 0,
                ],
            ];

            if ($discountAmount > 0) {
                if (!$accounts->has('4300')) {
                    abort(422, 'Sales discounts account 4300 not found.');
                }

                $creditNoteLines[] = [
                    'chart_of_account_id' => $accounts->get('4300')->id,
                    'description' => 'Reversal of original sales discount.',
                    'debit' => 0,
                    'credit' => $discountAmount,
                ];
            }

            if ($taxAmount > 0) {
                if (!$accounts->has('2120')) {
                    abort(422, 'Output tax payable account 2120 not found.');
                }

                $creditNoteLines[] = [
                    'chart_of_account_id' => $accounts->get('2120')->id,
                    'description' => 'Reversal of output tax.',
                    'debit' => $taxAmount,
                    'credit' => 0,
                ];
            }

            $creditNoteLines[] = [
                'chart_of_account_id' => $accounts->get('1121')->id,
                'description' => 'Customer accounts receivable credit.',
                'debit' => 0,
                'credit' => $totalAmount,
            ];

            $this->journalEntryService->createAndPost(
                data: [
                    'branch_id' => $branch->id,
                    'reference_number' => $creditNote->credit_note_number,
                    'description' => 'Sales credit note posted.',
                    'lines' => $creditNoteLines,
                ],
                companyId: $companyId,
                source: $creditNote,
                actor: auth()->user(),
                metadata: [
                    'sales_return_id' => $salesReturn->id,
                    'credit_note_id' => $creditNote->id,
                    'credit_note_number' => $creditNote->credit_note_number,
                ],
                entryDate: Carbon::parse($creditNote->credit_note_date)->toDateString()
            );

            // Adjust original sales invoice balance through credit note.
            $invoiceOldValues = $salesInvoice->getAttributes();
            $oldInvoiceStatus = $salesInvoice->status;

            $appliedAmount = min(
                (float) $salesInvoice->balance_amount,
                (float) $creditNote->total_amount
            );

            $creditNote->update([
                'applied_amount' => $appliedAmount,
                'refunded_amount' => 0,
                'remaining_amount' => round(
                    (float) $creditNote->total_amount - $appliedAmount,
                    2
                ),
            ]);

            $newBalance = round(
                (float) $salesInvoice->balance_amount - $appliedAmount,
                2
            );

            $newStatus = $newBalance <= 0
                ? 'credited'
                : ((float) $salesInvoice->paid_amount > 0
                    ? 'partially_paid'
                    : 'posted');

            $salesInvoice->update([
                'balance_amount' => $newBalance,
                'status' => $newStatus,
            ]);

            if ($oldInvoiceStatus !== $newStatus) {
                $statusHistory = $salesInvoice->statusHistories()->create([
                    'old_status' => $oldInvoiceStatus,
                    'new_status' => $newStatus,
                    'changed_by' => auth()->id(),
                    'notes' => 'Invoice balance adjusted through sales credit note.',
                ]);

                $this->auditService->log(
                    $statusHistory,
                    'created',
                    [],
                    $statusHistory->getAttributes(),
                    'Sales invoice status changed through credit note.'
                );
            }

            $this->auditService->log(
                $salesInvoice,
                'updated',
                $invoiceOldValues,
                $salesInvoice->getChanges(),
                'Sales invoice balance adjusted through sales credit note.'
            );

            // Reverse COGS when FIFO cost exists.
            if ($totalCogsReversal > 0) {

                foreach (['1131', '5100'] as $code) {
                    if (!$accounts->has($code)) {
                        abort(422, "Required COGS account {$code} not found.");
                    }
                }

                $this->journalEntryService->createAndPost(
                    data: [
                        'branch_id' => $branch->id,
                        'reference_number' => $salesReturn->return_number,
                        'description' => 'Cost of goods sold reversed through sales return.',
                        'lines' => [
                            [
                                'chart_of_account_id' => $accounts->get('1131')->id,
                                'description' => 'Inventory restored at original FIFO cost.',
                                'debit' => $totalCogsReversal,
                                'credit' => 0,
                            ],
                            [
                                'chart_of_account_id' => $accounts->get('5100')->id,
                                'description' => 'Reversal of cost of goods sold.',
                                'debit' => 0,
                                'credit' => $totalCogsReversal,
                            ],
                        ],
                    ],
                    companyId: $companyId,
                    source: $salesReturn,
                    actor: auth()->user(),
                    metadata: [
                        'sales_return_id' => $salesReturn->id,
                        'total_cogs_reversal' => $totalCogsReversal,
                    ],
                    entryDate: Carbon::parse($salesReturn->return_date)->toDateString()
                );
            }

            // Post the credit note.
            $creditNoteOldValues = $creditNote->getAttributes();

            $creditNote->update([
                'status' => 'posted',
                'posted_at' => now(),
            ]);

            $this->auditService->log(
                $creditNote,
                'posted',
                $creditNoteOldValues,
                $creditNote->getChanges()
            );

            // Finally post the sales return.
            $oldReturnValues = $salesReturn->getAttributes();

            $salesReturn->update([
                'status' => 'posted',
                'posted_at' => now(),
            ]);

            $this->auditService->log(
                $salesReturn,
                'posted',
                $oldReturnValues,
                $salesReturn->getChanges()
            );

            return response()->json([
                'message' => 'Sales return posted successfully.',
                'sales_return' => $salesReturn->fresh()->load([
                    'customer',
                    'warehouse',
                    'salesInvoice',
                    'items.product',
                    'items.unit',
                    'creditNote.items',
                ]),
                'credit_note' => $creditNote->fresh()->load('items'),
                'total_cogs_reversal' => $totalCogsReversal,
            ]);
        });
    }

    public function cancel(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        return DB::transaction(function () use ($branch, $id) {

            $salesReturn = SalesReturn::where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if (!in_array($salesReturn->status, ['draft', 'approved'])) {
                abort(422, 'Only draft or approved sales returns can be cancelled.');
            }

            if ($salesReturn->creditNote()->exists()) {
                abort(422, 'Sales return cannot be cancelled because a credit note exists.');
            }

            $oldValues = $salesReturn->getAttributes();

            $salesReturn->update([
                'status' => 'cancelled',
            ]);

            $this->auditService->log(
                $salesReturn,
                'cancelled',
                $oldValues,
                $salesReturn->getChanges(),
                'Sales return cancelled.'
            );

            return response()->json([
                'message' => 'Sales return cancelled successfully.',
                'sales_return' => $salesReturn->fresh()->load([
                    'customer',
                    'warehouse',
                    'salesInvoice',
                    'items.product',
                    'items.unit',
                ]),
            ]);
        });
    }
}