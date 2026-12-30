<?php

namespace App\Http\Controllers\Api\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryBatch;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\SupplierCreditNote;
use App\Models\SupplierCreditNoteItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    private function generateReturnNumber(
        string $branchId,
        string $returnDate
    ): string {
        $year = Carbon::parse($returnDate)->format('Y');

        $prefix = "PRN-{$year}-";

        $lastReturn = PurchaseReturn::query()
            ->where('branch_id', $branchId)
            ->where('return_number', 'like', $prefix . '%')
            ->orderByDesc('return_number')
            ->value('return_number');

        $sequence = 1;

        if (
            $lastReturn &&
            preg_match('/^PRN-\d{4}-(\d+)$/', $lastReturn, $matches)
        ) {
            $sequence = ((int) $matches[1]) + 1;
        }

        do {
            $returnNumber = $prefix . str_pad(
                (string) $sequence,
                4,
                '0',
                STR_PAD_LEFT
            );

            $exists = PurchaseReturn::query()
                ->where('branch_id', $branchId)
                ->where('return_number', $returnNumber)
                ->exists();

            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $returnNumber;
    }

    private function generateSupplierCreditNoteNumber(
        string $branchId,
        string $creditNoteDate
    ): string {
        $year = Carbon::parse($creditNoteDate)->format('Y');

        $prefix = "SCN-{$year}-";

        $lastCreditNote = SupplierCreditNote::query()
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

            $exists = SupplierCreditNote::query()
                ->where('branch_id', $branchId)
                ->where('credit_note_number', $creditNoteNumber)
                ->exists();

            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $creditNoteNumber;
    }

    private function allocateReturnItemToInvoices(
        PurchaseReturn $purchaseReturn,
        PurchaseReturnItem $returnItem,
        string $companyId
    ): array {

        // 1. Lock eligible supplier invoices.
        $invoices = SupplierInvoice::query()
            ->where('branch_id', $purchaseReturn->branch_id)
            ->where('supplier_id', $purchaseReturn->supplier_id)
            ->where('goods_receipt_id', $purchaseReturn->goods_receipt_id)
            ->whereHas('supplier', function ($query) use ($companyId) {
                $query->where('company_id', $companyId);
            })
            ->whereIn('status', [
                'posted',
                'partially_paid',
                'paid',
            ])
            ->orderBy('invoice_date')
            ->orderBy('created_at')
            ->lockForUpdate()
            ->get();

        if ($invoices->isEmpty()) {
            return [
                'allocations' => [],
                'uninvoiced_quantity' => (float) $returnItem->quantity,
            ];
        }

        // 2. Lock invoice items in oldest invoice order.
        $invoiceItems = collect();

        foreach ($invoices as $invoice) {
            $items = SupplierInvoiceItem::query()
                ->where('supplier_invoice_id', $invoice->id)
                ->where('goods_receipt_item_id', $returnItem->goods_receipt_item_id)
                ->where('is_removed', false)
                ->lockForUpdate()
                ->get();

            $invoiceItems = $invoiceItems->concat($items);
        }

        if ($invoiceItems->isEmpty()) {
            return [
                'allocations' => [],
                'uninvoiced_quantity' => (float) $returnItem->quantity,
            ];
        }

        // 3. Get quantities already credited.
        $creditedQuantities = SupplierCreditNoteItem::query()
            ->whereIn('supplier_invoice_item_id', $invoiceItems->pluck('id'))
            ->selectRaw(
                'supplier_invoice_item_id, SUM(quantity) as credited_quantity'
            )
            ->groupBy('supplier_invoice_item_id')
            ->pluck('credited_quantity', 'supplier_invoice_item_id');

        // 4. Allocate return quantity.
        $remainingReturnQuantity = (float) $returnItem->quantity;
        $allocations = [];

        foreach ($invoiceItems as $invoiceItem) {

            if ($remainingReturnQuantity <= 0.00000001) {
                break;
            }

            $alreadyCredited = (float) (
                $creditedQuantities[$invoiceItem->id] ?? 0
            );

            $remainingInvoiceQuantity =
                (float) $invoiceItem->quantity - $alreadyCredited;

            if ($remainingInvoiceQuantity <= 0.00000001) {
                continue;
            }

            $allocatedQuantity = min(
                $remainingReturnQuantity,
                $remainingInvoiceQuantity
            );

            $allocations[] = [
                'supplier_invoice' => $invoices->firstWhere(
                    'id',
                    $invoiceItem->supplier_invoice_id
                ),
                'supplier_invoice_item' => $invoiceItem,
                'quantity' => $allocatedQuantity,
                'purchase_return_item' => $returnItem,
            ];

            $remainingReturnQuantity -= $allocatedQuantity;
        }

        return [
            'allocations' => $allocations,
            'uninvoiced_quantity' => max(0, $remainingReturnQuantity),
        ];
    }

    private function calculateCreditNoteItemAmounts(
        SupplierInvoiceItem $invoiceItem,
        float $quantity
    ): array {

        $invoiceQuantity = (float) $invoiceItem->quantity;

        if ($invoiceQuantity <= 0 || $quantity <= 0) {
            abort(422, 'Invalid supplier invoice item quantity.');
        }

        $ratio = $quantity / $invoiceQuantity;

        $subtotal = round(
            $quantity * (float) $invoiceItem->unit_cost,
            2
        );

        $discountAmount = round(
            (float) $invoiceItem->discount_amount * $ratio,
            2
        );

        $taxAmount = round(
            (float) $invoiceItem->tax_amount * $ratio,
            2
        );

        $totalAmount = round(
            $subtotal - $discountAmount + $taxAmount,
            2
        );

        return [
            'quantity' => $quantity,
            'unit_cost' => $invoiceItem->unit_cost,
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
        ];
    }

    private function createSupplierCreditNote(
        PurchaseReturn $purchaseReturn,
        SupplierInvoice $supplierInvoice,
        array $allocations
    ): SupplierCreditNote {

        if (empty($allocations)) {
            abort(422, 'Supplier credit note requires at least one allocated item.');
        }

        // 1. Calculate credit note item amounts.
        $preparedItems = [];

        $subtotal = 0;
        $discountTotal = 0;
        $taxTotal = 0;
        $totalAmount = 0;

        foreach ($allocations as $allocation) {

            $invoiceItem = $allocation['supplier_invoice_item'];
            $returnItem = $allocation['purchase_return_item'];
            $quantity = (float) $allocation['quantity'];

            $amounts = $this->calculateCreditNoteItemAmounts(
                $invoiceItem,
                $quantity
            );

            $preparedItems[] = [
                'purchase_return_item_id' => $returnItem->id,
                'supplier_invoice_item_id' => $invoiceItem->id,
                ...$amounts,
            ];

            $subtotal += $amounts['subtotal'];
            $discountTotal += $amounts['discount_amount'];
            $taxTotal += $amounts['tax_amount'];
            $totalAmount += $amounts['total_amount'];
        }

        $subtotal = round($subtotal, 2);
        $discountTotal = round($discountTotal, 2);
        $taxTotal = round($taxTotal, 2);
        $totalAmount = round($totalAmount, 2);

        if ($totalAmount <= 0) {
            abort(422, 'Supplier credit note amount must be greater than zero.');
        }

        // 2. Create supplier credit note.
        $creditNote = SupplierCreditNote::create([
            'supplier_id' => $supplierInvoice->supplier_id,
            'supplier_invoice_id' => $supplierInvoice->id,
            'purchase_return_id' => $purchaseReturn->id,
            'branch_id' => $purchaseReturn->branch_id,

            'credit_note_number' => $this->generateSupplierCreditNoteNumber(
                $purchaseReturn->branch_id,
                Carbon::parse($purchaseReturn->return_date)->toDateString()
            ),

            'credit_note_date' => $purchaseReturn->return_date,
            'subtotal' => $subtotal,
            'discount_amount' => $discountTotal,
            'tax_amount' => $taxTotal,
            'total_amount' => $totalAmount,

            'applied_amount' => 0,
            'refunded_amount' => 0,
            'remaining_amount' => $totalAmount,

            'status' => 'posted',
            'notes' => 'Generated automatically from Purchase Return: '
                . $purchaseReturn->return_number,

            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);

        // 3. Create credit note items.
        $creditNote->items()->createMany($preparedItems);

        return $creditNote;
    }

    private function createSupplierCreditNoteJournalEntry(
        SupplierCreditNote $creditNote,
        string $companyId
    ): JournalEntry {

        $creditNote->loadMissing('items.purchaseReturnItem');

        $accounts = ChartOfAccount::query()
            ->where('company_id', $companyId)
            ->whereIn('account_code', ['2111', '1140', '1131', '5290'])
            ->where('status', true)
            ->get()
            ->keyBy('account_code');

        foreach (['2111', '1140', '1131', '5290'] as $code) {
            abort_unless(
                $accounts->has($code),
                422,
                "Required account {$code} is missing or inactive."
            );
        }

        $inventoryValue = 0;

        foreach ($creditNote->items as $item) {
            $returnItem = $item->purchaseReturnItem;

            $inventoryValue += round(
                (float) $item->quantity * (float) $returnItem->unit_cost,
                2
            );
        }

        $inventoryValue = round($inventoryValue, 2);

        $creditNoteAmount = round((float) $creditNote->total_amount, 2);
        $taxAmount = round((float) $creditNote->tax_amount, 2);

        $netGoodsValue = round(
            (float) $creditNote->subtotal
            - (float) $creditNote->discount_amount,
            2
        );

        $purchasePriceVariance = round(
            $netGoodsValue - $inventoryValue,
            2
        );

        $lines = [
            [
                'account_id' => $accounts['2111']->id,
                'debit' => $creditNoteAmount,
                'credit' => 0,
                'description' => 'Supplier payable reduced through credit note.',
            ],
            [
                'account_id' => $accounts['1131']->id,
                'debit' => 0,
                'credit' => $inventoryValue,
                'description' => 'Inventory returned to supplier.',
            ],
        ];

        if ($taxAmount > 0) {
            $lines[] = [
                'account_id' => $accounts['1140']->id,
                'debit' => 0,
                'credit' => $taxAmount,
                'description' => 'Input tax reversed on supplier return.',
            ];
        }

        if ($purchasePriceVariance > 0) {
            $lines[] = [
                'account_id' => $accounts['5290']->id,
                'debit' => 0,
                'credit' => $purchasePriceVariance,
                'description' => 'Purchase price variance reversal.',
            ];
        } elseif ($purchasePriceVariance < 0) {
            $lines[] = [
                'account_id' => $accounts['5290']->id,
                'debit' => abs($purchasePriceVariance),
                'credit' => 0,
                'description' => 'Purchase price variance reversal.',
            ];
        }

        return $this->journalEntryService->createAndPost(
            data: [
                'branch_id' => $creditNote->branch_id,
                'reference_number' => $creditNote->credit_note_number,
                'description' => 'Supplier credit note - ' . $creditNote->credit_note_number,
                'lines' => $lines,
            ],
            companyId: $companyId,
            source: $creditNote,
            actor: auth()->user(),
            metadata: [
                'supplier_credit_note_id' => $creditNote->id,
                'purchase_return_id' => $creditNote->purchase_return_id,
                'supplier_invoice_id' => $creditNote->supplier_invoice_id,
            ],
            entryDate: Carbon::parse($creditNote->credit_note_date)->toDateString()
        );
    }

    private function deductPurchaseReturnFifo(
        PurchaseReturn $purchaseReturn,
        PurchaseReturnItem $returnItem,
        string $companyId,
        string $branchId
    ): float {

        $remainingToDeduct = (float) $returnItem->base_quantity;
        $totalInventoryCost = 0;

        $fifoBatches = InventoryBatch::query()
            ->where('warehouse_id', $purchaseReturn->warehouse_id)
            ->where('product_id', $returnItem->product_id)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('received_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($fifoBatches as $batch) {

            if ($remainingToDeduct <= 0) {
                break;
            }

            $availableQuantity = (float) $batch->remaining_quantity;

            $deductedQuantity = min(
                $availableQuantity,
                $remainingToDeduct
            );

            if ($deductedQuantity <= 0) {
                continue;
            }
            
            $oldBatchValues = $batch->getAttributes();

            $batch->remaining_quantity = round(
                $availableQuantity - $deductedQuantity,
                8
            );

            $batch->save();

            $batchCost = round(
                $deductedQuantity * (float) $batch->unit_cost,
                2
            );

            $totalInventoryCost += $batchCost;

            $this->auditService->log(
                $batch,
                'updated',
                $oldBatchValues,
                $batch->getChanges(),
                'FIFO batch quantity deducted through purchase return.',
                [
                    'purchase_return_id' => $purchaseReturn->id,
                    'purchase_return_item_id' => $returnItem->id,
                    'deducted_quantity' => $deductedQuantity,
                    'deducted_cost' => $batchCost,
                ],
                auth()->user(),
                $companyId,
                $branchId
            );

            $remainingToDeduct = round(
                $remainingToDeduct - $deductedQuantity,
                8
            );
        }

        if ($remainingToDeduct > 0.00000001) {
            throw ValidationException::withMessages([
                'stock' => "Insufficient FIFO batch quantity for product {$returnItem->product_id}.",
            ]);
        }

        return round($totalInventoryCost, 2);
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

            // 4. Create draft purchase return.
            $purchaseReturn = PurchaseReturn::create([
                'supplier_id' => $purchaseOrder->supplier_id,
                'branch_id' => $branch->id,
                'warehouse_id' => $goodsReceipt->warehouse_id,
                'goods_receipt_id' => $goodsReceipt->id,
                'return_number' => $this->generateReturnNumber(
                    $branch->id,
                    $validated['return_date']
                ),
                'return_date' => $validated['return_date'],
                'status' => 'draft',
                'reason' => $validated['reason'] ?? null,
                'total_amount' => 0,
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $totalAmount = 0;
            $preparedItems = [];

            // 5. Process return items.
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

                // 6. Calculate previously reserved and posted returns.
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

                // 7. Calculate base quantity and amount.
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

            // 8. Save return items.
            $purchaseReturn->items()->createMany(
                array_map(function ($item) {
                    unset($item['purchase_return_id']);
                    return $item;
                }, $preparedItems)
            );

            // 9. Update return total.
            $purchaseReturn->total_amount = round($totalAmount, 2);
            $purchaseReturn->save();

            // 10. Audit purchase return.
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

            // 11. Audit return items.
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
        $branchId = $branch->id;

        return DB::transaction(function () use (
            $id,
            $branch,
            $companyId,
            $branchId
        ) {

            // 1. Lock purchase return within active branch.
            $purchaseReturn = PurchaseReturn::where('branch_id', $branchId)
                ->whereHas('supplier', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->lockForUpdate()
                ->findOrFail($id);

            if ($purchaseReturn->status !== 'approved') {
                abort(422, 'Only approved purchase returns can be posted.');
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
                abort(422, 'Original goods receipt must be posted.');
            }

            if (
                $purchaseReturn->warehouse_id !== $goodsReceipt->warehouse_id
            ) {
                abort(422, 'Purchase return warehouse does not match original GRN.');
            }

            // 3. Lock purchase return items.
            $returnItems = $purchaseReturn->items()
                ->lockForUpdate()
                ->get();

            if ($returnItems->isEmpty()) {
                abort(422, 'Cannot post a purchase return without items.');
            }

            // 4. Lock and validate original GRN items.
            $receiptItemIds = $returnItems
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
                abort(422, 'One or more return items do not belong to the original GRN.');
            }

            // 5. Validate returnable quantities again.
            foreach ($returnItems as $item) {

                $receiptItem = $receiptItems->get(
                    $item->goods_receipt_item_id
                );

                if (
                    $item->product_id !== $receiptItem->product_id ||
                    $item->unit_id !== $receiptItem->unit_id
                ) {
                    abort(422, 'Purchase return item does not match its original GRN item.');
                }

                $previouslyReturnedQuantity = (float) PurchaseReturnItem::where(
                    'goods_receipt_item_id',
                    $receiptItem->id
                )
                    ->where('purchase_return_id', '!=', $purchaseReturn->id)
                    ->whereHas('purchaseReturn', function ($query) {
                        $query->whereIn('status', [
                            'approved',
                            'posted',
                        ]);
                    })
                    ->sum('quantity');

                $remainingQuantity =
                    (float) $receiptItem->received_quantity
                    - $previouslyReturnedQuantity;

                if (
                    (float) $item->quantity >
                    $remainingQuantity + 0.00000001
                ) {
                    abort(
                        422,
                        "Return quantity exceeds remaining GRN quantity for product ID: {$item->product_id}."
                    );
                }

                if (
                    abs(
                        (float) $item->base_quantity -
                        (
                            (float) $item->quantity *
                            (float) $item->conversion_factor
                        )
                    ) > 0.00000001
                ) {
                    abort(422, 'Invalid base quantity found in purchase return item.');
                }
            }

            // 5.1 Allocate returned quantities to supplier invoices.
            $creditNoteAllocationsByInvoice = [];
            $uninvoicedReturnQuantityByItem = [];

            foreach ($returnItems as $returnItem) {

                $allocationResult = $this->allocateReturnItemToInvoices(
                    $purchaseReturn,
                    $returnItem,
                    $companyId
                );

                foreach ($allocationResult['allocations'] as $allocation) {

                    $invoice = $allocation['supplier_invoice'];

                    $creditNoteAllocationsByInvoice[$invoice->id]['supplier_invoice']
                        = $invoice;

                    $creditNoteAllocationsByInvoice[$invoice->id]['allocations'][] = [
                        'purchase_return_item' => $returnItem,
                        'supplier_invoice_item' => $allocation['supplier_invoice_item'],
                        'quantity' => $allocation['quantity'],
                    ];
                }

                $uninvoicedReturnQuantityByItem[$returnItem->id] =
                    (float) $allocationResult['uninvoiced_quantity'];
            }

            $fifoInventoryCostByReturnItem = [];

            // 6. Process stock deduction.
            foreach ($returnItems as $item) {

                $baseQuantity = (float) $item->base_quantity;
                $now = now();

                if ($baseQuantity <= 0) {
                    abort(422, 'Invalid return base quantity.');
                }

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

                $oldBalance = (float) $stockBalance->on_hand_quantity;
                $reservedQuantity = (float) $stockBalance->reserved_quantity;

                $availableQuantity = $oldBalance - $reservedQuantity;

                if ($baseQuantity > $availableQuantity + 0.00000001) {
                    abort(
                        422,
                        "Insufficient available stock for product ID: {$item->product_id}. Available quantity: {$availableQuantity}"
                    );
                }

                $fifoInventoryCostByReturnItem[$item->id] =
                    $this->deductPurchaseReturnFifo(
                        $purchaseReturn,
                        $item,
                        $companyId,
                        $branchId
                    );

                $newBalance = $oldBalance - $baseQuantity;

                // 7. Update stock balance.
                $oldBalanceValues = [
                    'on_hand_quantity' => $stockBalance->on_hand_quantity,
                    'reserved_quantity' => $stockBalance->reserved_quantity,
                ];

                $stockBalance->on_hand_quantity = $newBalance;
                $stockBalance->save();

                $this->auditService->log(
                    $stockBalance,
                    'updated',
                    $oldBalanceValues,
                    [
                        'on_hand_quantity' => $stockBalance->on_hand_quantity,
                        'reserved_quantity' => $stockBalance->reserved_quantity,
                    ],
                    'Stock balance updated through purchase return posting.',
                    [
                        'purchase_return_id' => $purchaseReturn->id,
                    ],
                    auth()->user(),
                    $companyId,
                    $branchId
                );

                // 8. Create outgoing stock movement.
                $movement = new StockMovement();

                $movement->forceFill([
                    'warehouse_id' => $purchaseReturn->warehouse_id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->unit_id,
                    'movement_type' => 'purchase_return',
                    'direction' => 'out',
                    'quantity' => $item->quantity,
                    'conversion_factor' => $item->conversion_factor,
                    'base_quantity' => $baseQuantity,
                    'balance_after' => $newBalance,
                    'reference_type' => $purchaseReturn->getMorphClass(),
                    'reference_id' => $purchaseReturn->id,
                    'notes' => $item->notes ?? $purchaseReturn->reason,
                    'created_by' => auth()->id(),
                    'created_at' => $now,
                ]);

                $movement->save();

                $this->auditService->log(
                    $movement,
                    'created',
                    null,
                    [
                        'movement_type' => 'purchase_return',
                        'direction' => 'out',
                        'quantity' => $item->quantity,
                        'base_quantity' => $baseQuantity,
                        'balance_after' => $newBalance,
                        'reference_id' => $purchaseReturn->id,
                    ],
                    'Outgoing stock movement created through purchase return.',
                    [],
                    auth()->user(),
                    $companyId,
                    $branchId
                );
            }

            // 8.1 Calculate uninvoiced return value using actual FIFO cost.
            $uninvoicedReturnValue = 0;

            foreach ($returnItems as $returnItem) {

                $uninvoicedQuantity =
                    $uninvoicedReturnQuantityByItem[$returnItem->id] ?? 0;

                if ($uninvoicedQuantity <= 0) {
                    continue;
                }

                $fifoInventoryCost =
                    $fifoInventoryCostByReturnItem[$returnItem->id] ?? 0;

                $returnQuantity = (float) $returnItem->quantity;

                if ($returnQuantity <= 0) {
                    abort(422, 'Invalid purchase return quantity.');
                }

                $uninvoicedRatio = $uninvoicedQuantity / $returnQuantity;

                $uninvoicedReturnValue += round(
                    $fifoInventoryCost * $uninvoicedRatio,
                    2
                );
            }

            $uninvoicedReturnValue = round($uninvoicedReturnValue, 2);

            // 9. Create supplier credit notes.
            $createdCreditNotes = [];

            foreach ($creditNoteAllocationsByInvoice as $invoiceData) {

                $creditNote = $this->createSupplierCreditNote(
                    $purchaseReturn,
                    $invoiceData['supplier_invoice'],
                    $invoiceData['allocations']
                );

                // Generate and post the accounting entry.
                $creditNoteJournalEntry = $this->createSupplierCreditNoteJournalEntry(
                    $creditNote,
                    $companyId
                );

                // Link journal entry with supplier credit note.
                $creditNote->update([
                    'journal_entry_id' => $creditNoteJournalEntry->id,
                ]);

                $createdCreditNotes[] = $creditNote;

                $this->auditService->log(
                    $creditNote,
                    'created',
                    null,
                    $creditNote->getAttributes(),
                    'Supplier credit note generated automatically from purchase return.',
                    [
                        'purchase_return_id' => $purchaseReturn->id,
                        'supplier_invoice_id' => $creditNote->supplier_invoice_id,
                        'items_count' => count($invoiceData['allocations']),
                        'total_amount' => $creditNote->total_amount,
                    ],
                    auth()->user(),
                    $companyId,
                    $branchId
                );
            }

            // 9. Create journal entry.
            $journalEntry = $this->createPurchaseReturnJournalEntry(
                $purchaseReturn,
                $uninvoicedReturnValue,
                $companyId
            );

            // 10. Mark purchase return as posted.
            $oldValues = [
                'status' => $purchaseReturn->status,
                'posted_at' => $purchaseReturn->posted_at,
            ];

            $purchaseReturn->status = 'posted';
            $purchaseReturn->posted_at = now();
            $purchaseReturn->save();

            // 11. Audit purchase return posting.
            $this->auditService->log(
                $purchaseReturn,
                'posted',
                $oldValues,
                [
                    'status' => $purchaseReturn->status,
                    'posted_at' => $purchaseReturn->posted_at,
                ],
                'Purchase return posted and stock updated.',
                [
                    'goods_receipt_id' => $goodsReceipt->id,
                    'journal_entry_id' => $journalEntry?->id,
                    'items_count' => $returnItems->count(),
                    'total_amount' => $purchaseReturn->total_amount,
                ],
                auth()->user(),
                $companyId,
                $branchId
            );

            return response()->json([
                'message' => 'Purchase return posted successfully. Stock has been updated.',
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
                    'supplierCreditNotes.items',
                    'supplierCreditNotes.supplierInvoice',
                    'supplierCreditNotes.journalEntry',
                ]),
                'journal_entry_id' => $journalEntry?->id,
                'supplier_credit_notes' => collect($createdCreditNotes)->map(function ($creditNote) {
                    return [
                        'id' => $creditNote->id,
                        'credit_note_number' => $creditNote->credit_note_number,
                        'supplier_invoice_id' => $creditNote->supplier_invoice_id,
                        'total_amount' => $creditNote->total_amount,
                        'journal_entry_id' => $creditNote->journal_entry_id,
                        'remaining_amount' => $creditNote->remaining_amount,
                        'status' => $creditNote->status,
                    ];
                })->values(),
            ]);
        });
    }

    private function createPurchaseReturnJournalEntry(
        PurchaseReturn $purchaseReturn,
        float $uninvoicedReturnValue,
        string $companyId
    ): ?JournalEntry {

        $uninvoicedReturnValue = round($uninvoicedReturnValue, 2);

        // No uninvoiced quantity means no GRNI journal entry.
        if ($uninvoicedReturnValue <= 0) {
            return null;
        }

        $accounts = ChartOfAccount::where('company_id', $companyId)
            ->whereIn('account_code', ['1131', '2160'])
            ->where('status', true)
            ->where('is_control_account', true)
            ->get()
            ->keyBy('account_code');

        abort_unless(
            $accounts->has('1131') && $accounts->has('2160'),
            422,
            'Inventory Control or GRNI account is missing or inactive.'
        );

        $returnDate = Carbon::parse(
            $purchaseReturn->return_date
        )->toDateString();

        return $this->journalEntryService->createAndPost(
            data: [
                'branch_id' => $purchaseReturn->branch_id,
                'reference_number' => $purchaseReturn->return_number,
                'description' => 'Uninvoiced inventory returned to supplier.',
                'lines' => [
                    [
                        'chart_of_account_id' => $accounts->get('2160')->id,
                        'description' => 'GRNI reduction against uninvoiced purchase return.',
                        'debit' => $uninvoicedReturnValue,
                        'credit' => 0,
                    ],
                    [
                        'chart_of_account_id' => $accounts->get('1131')->id,
                        'description' => 'Inventory reduction against purchase return.',
                        'debit' => 0,
                        'credit' => $uninvoicedReturnValue,
                    ],
                ],
            ],
            companyId: $companyId,
            source: $purchaseReturn,
            actor: auth()->user(),
            metadata: [
                'purchase_return_id' => $purchaseReturn->id,
                'goods_receipt_id' => $purchaseReturn->goods_receipt_id,
                'warehouse_id' => $purchaseReturn->warehouse_id,
                'uninvoiced_return_value' => $uninvoicedReturnValue,
            ],
            entryDate: $returnDate
        );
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
