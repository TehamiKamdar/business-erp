<?php

namespace App\Http\Controllers\Api\Sales;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\Delivery;
use App\Models\DeliveryStatusHistory;
use App\Models\InventoryBatch;
use App\Models\InventoryBatchAllocation;
use App\Models\JournalEntry;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryController extends Controller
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

    private function generateDeliveryNumber(
        string $branchId,
        string $deliveryDate
    ): string {
        $year = Carbon::parse($deliveryDate)->format('Y');
        $prefix = "DN-{$year}-";

        $lastNumber = Delivery::query()
            ->whereHas('salesOrder', function ($query) use ($branchId) {
                $query->where('branch_id', $branchId);
            })
            ->where('delivery_number', 'like', $prefix . '%')
            ->orderByDesc('delivery_number')
            ->value('delivery_number');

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
        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $deliveries = Delivery::query()
            ->with([
                'salesOrder.customer',
                'salesOrder.branch',
                'warehouse',
                'creator',
                'items.product',
                'items.unit',
            ])
            ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId)
                    ->whereIn(
                        'branches.id',
                        auth()->user()->branches()
                            ->select('branches.id')
                    );
            })

            // Branch filter
            ->when($request->filled('branch_id'), function ($query) use ($request) {
                $query->whereHas('salesOrder', function ($salesQuery) use ($request) {
                    $salesQuery->where('branch_id', $request->branch_id);
                });
            })

            // Warehouse filter
            ->when($request->filled('warehouse_id'), function ($query) use ($request) {
                $query->where('warehouse_id', $request->warehouse_id);
            })

            // Sales Order filter
            ->when($request->filled('sales_order_id'), function ($query) use ($request) {
                $query->where('sales_order_id', $request->sales_order_id);
            })

            // Status filter
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })

            // Date range filter
            ->when($request->filled('from_date'), function ($query) use ($request) {
                $query->whereDate('delivery_date', '>=', $request->from_date);
            })

            ->when($request->filled('to_date'), function ($query) use ($request) {
                $query->whereDate('delivery_date', '<=', $request->to_date);
            })

            // Search
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->search;

                $query->where(function ($searchQuery) use ($search) {
                    $searchQuery->where('delivery_number', 'like', "%{$search}%")
                        ->orWhereHas('salesOrder', function ($salesQuery) use ($search) {
                            $salesQuery->where('order_number', 'like', "%{$search}%");
                        });
                });
            })

            ->latest()
            ->paginate(15)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => $deliveries,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'sales_order_id' => ['required', 'uuid', 'exists:sales_orders,id'],
            'delivery_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],

            'items' => ['required', 'array', 'min:1'],
            'items.*.sales_order_item_id' => [
                'required',
                'uuid',
                'distinct',
            ],
            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],
            'items.*.notes' => ['nullable', 'string'],
        ]);

        $branch = $this->currentBranch($request)
            ?? abort(403, 'Active branch context is missing.');

        $companyId = $branch->company_id;

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $branch
        ) {
            DB::table('branches')
                ->where('id', $branch->id)
                ->lockForUpdate()
                ->first();

            $deliveryDate = now()->toDateString();

            $deliveryNumber = $this->generateDeliveryNumber(
                $branch->id,
                $deliveryDate
            );

            $salesOrder = SalesOrder::query()
                ->whereKey($validated['sales_order_id'])
                ->where('branch_id', $branch->id)
                ->whereHas('branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($salesOrder->status, [
                'approved',
                'partially_delivered',
            ])) {
                throw ValidationException::withMessages([
                    'sales_order_id' => 'Only approved or partially delivered sales orders can create deliveries.',
                ]);
            }
            
            $orderItems = $salesOrder->items()
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($orderItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Sales order has no items.',
                ]);
            }

            // Calculate quantities already included in other active deliveries.
            // Cancelled deliveries are excluded.
            $alreadyDelivered = DB::table('delivery_items')
                ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
                ->where('deliveries.sales_order_id', $salesOrder->id)
                ->where('deliveries.status', '!=', 'cancelled')
                ->select(
                    'delivery_items.sales_order_item_id',
                    DB::raw('SUM(delivery_items.base_quantity) as total_quantity')
                )
                ->groupBy('delivery_items.sales_order_item_id')
                ->pluck('total_quantity', 'sales_order_item_id');

            $preparedItems = [];

            foreach ($validated['items'] as $index => $item) {

                $orderItem = $orderItems->get($item['sales_order_item_id']);

                if (!$orderItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}.sales_order_item_id" =>
                            'Selected item does not belong to this sales order.',
                    ]);
                }

                $quantity = (float) $item['quantity'];

                $conversionFactor = (float) $orderItem->conversion_factor;

                $baseQuantity = round(
                    $quantity * $conversionFactor,
                    8
                );

                $alreadyAllocated = (float) (
                    $alreadyDelivered[$orderItem->id] ?? 0
                );

                $remainingQuantity = round(
                    (float) $orderItem->base_quantity - $alreadyAllocated,
                    8
                );

                if ($baseQuantity > $remainingQuantity) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" =>
                            "Delivery quantity exceeds remaining order quantity. Remaining base quantity: {$remainingQuantity}.",
                    ]);
                }

                $preparedItems[] = [
                    'sales_order_item_id' => $orderItem->id,
                    'product_id' => $orderItem->product_id,
                    'unit_id' => $orderItem->unit_id,
                    'quantity' => $quantity,
                    'conversion_factor' => $conversionFactor,
                    'base_quantity' => $baseQuantity,
                    'notes' => $item['notes'] ?? null,
                ];

                // Include this delivery's quantity when processing subsequent items.
                $alreadyDelivered[$orderItem->id] =
                    $alreadyAllocated + $baseQuantity;
            }

            $delivery = Delivery::create([
                'sales_order_id' => $salesOrder->id,
                'warehouse_id' => $salesOrder->warehouse_id,
                'delivery_number' => $deliveryNumber,
                'delivery_date' => $validated['delivery_date'],
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($preparedItems as $item) {

                $deliveryItem = $delivery->items()->create($item);

            $this->auditService->log(
                    $deliveryItem,
                    'created',
                    null,
                    $deliveryItem->getAttributes(),
                    'Delivery item created.',
                    [
                        'delivery_id' => $delivery->id,
                        'sales_order_id' => $salesOrder->id,
                    ],
                    null,
                    $companyId,
                    $salesOrder->branch_id
                );
            }

            DeliveryStatusHistory::create([
                'delivery_id' => $delivery->id,
                'old_status' => null,
                'new_status' => 'draft',
                'changed_by' => auth()->id(),
                'notes' => 'Delivery created.',
            ]);

            $this->auditService->log(
                $delivery,
                'created',
                null,
                $delivery->getAttributes(),
                'Draft delivery created.',
                [
                    'sales_order_id' => $salesOrder->id,
                    'delivery_number' => $delivery->delivery_number,
                ],
                null,
                $companyId,
                $salesOrder->branch_id
            );

            return response()->json([
                'success' => true,
                'message' => 'Draft delivery created successfully.',
                'data' => $delivery->load([
                    'salesOrder.customer',
                    'warehouse',
                    'items.product',
                    'items.unit',
                ]),
            ], 201);
        });
    }

    public function show(string $id)
    {
        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $delivery = Delivery::query()
            ->with([
                'salesOrder.customer',
                'salesOrder.branch',
                'salesOrder.warehouse',
                'salesOrder.items.product',
                'salesOrder.items.unit',
                'warehouse',
                'creator',
                'items.product',
                'items.unit',
                'items.salesOrderItem',
                'statusHistories.changedBy',
            ])
            ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                $query->where('company_id', $companyId)
                    ->whereIn(
                        'branches.id',
                        auth()->user()->branches()
                            ->select('branches.id')
                    );
            })
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $delivery,
        ]);
    }
    
    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'delivery_date' => ['sometimes', 'required', 'date'],
            'notes' => ['nullable', 'string'],

            'items' => ['sometimes', 'required', 'array', 'min:1'],

            'items.*.sales_order_item_id' => [
                'required',
                'uuid',
                'distinct',
            ],

            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'items.*.notes' => ['nullable', 'string'],
        ]);

        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $delivery = DB::transaction(function () use (
            $id,
            $validated,
            $companyId
        ) {
            $delivery = Delivery::query()
                ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId)
                        ->whereIn(
                            'branches.id',
                            auth()->user()->branches()->select('branches.id')
                        );
                })
                ->lockForUpdate()
                ->findOrFail($id);

            if ($delivery->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft deliveries can be updated.',
                ]);
            }

            $salesOrder = SalesOrder::query()
                ->with('items')
                ->findOrFail($delivery->sales_order_id);

            $existingItems = $delivery->items()
                ->lockForUpdate()
                ->get();

            $oldDeliveryValues = $delivery->getOriginal();

            if (array_key_exists('delivery_date', $validated)) {
                $delivery->delivery_date = $validated['delivery_date'];
            }

            if (array_key_exists('notes', $validated)) {
                $delivery->notes = $validated['notes'];
            }

            if (isset($validated['items'])) {

                $orderItems = $salesOrder->items->keyBy('id');

                $alreadyDelivered = DB::table('delivery_items')
                    ->join('deliveries', 'deliveries.id', '=', 'delivery_items.delivery_id')
                    ->where('deliveries.sales_order_id', $salesOrder->id)
                    ->where('deliveries.status', '!=', 'cancelled')
                    ->where('deliveries.id', '!=', $delivery->id)
                    ->select(
                        'delivery_items.sales_order_item_id',
                        DB::raw('SUM(delivery_items.base_quantity) as total_base_quantity')
                    )
                    ->groupBy('delivery_items.sales_order_item_id')
                    ->pluck('total_base_quantity', 'sales_order_item_id');

                $preparedItems = [];

                foreach ($validated['items'] as $item) {

                    $orderItem = $orderItems->get($item['sales_order_item_id']);

                    if (!$orderItem) {
                        throw ValidationException::withMessages([
                            'items' => 'Selected item does not belong to this sales order.',
                        ]);
                    }

                    $baseQuantity = round(
                        $item['quantity'] * (float) $orderItem->conversion_factor,
                        8
                    );

                    $previouslyAllocated = (float) ($alreadyDelivered[$orderItem->id] ?? 0);

                    $remainingQuantity = round(
                        (float) $orderItem->base_quantity - $previouslyAllocated,
                        8
                    );

                    if ($baseQuantity > $remainingQuantity) {
                        throw ValidationException::withMessages([
                            'items' => "Delivery quantity exceeds remaining quantity for product {$orderItem->product_id}.",
                        ]);
                    }

                    $preparedItems[] = [
                        'sales_order_item_id' => $orderItem->id,
                        'product_id' => $orderItem->product_id,
                        'unit_id' => $orderItem->unit_id,
                        'quantity' => $item['quantity'],
                        'conversion_factor' => $orderItem->conversion_factor,
                        'base_quantity' => $baseQuantity,
                        'notes' => $item['notes'] ?? null,
                    ];
                }

                foreach ($existingItems as $existingItem) {

                    $oldValues = $existingItem->getAttributes();

                    $existingItem->delete();

                    $this->auditService->log(
                        $existingItem,
                        'deleted',
                        $oldValues,
                        null,
                        'Delivery item removed during draft delivery update.',
                        [],
                        null,
                        $companyId,
                        $salesOrder->branch_id
                    );
                }

                foreach ($preparedItems as $itemData) {

                    $deliveryItem = $delivery->items()->create($itemData);

                    $this->auditService->log(
                        $deliveryItem,
                        'created',
                        null,
                        $deliveryItem->getAttributes(),
                        'Delivery item added during draft delivery update.',
                        [],
                        null,
                        $companyId,
                        $salesOrder->branch_id
                    );
                }
            }

            $delivery->save();

            $this->auditService->log(
                $delivery,
                'updated',
                $oldDeliveryValues,
                $delivery->getChanges(),
                'Draft delivery updated.',
                [],
                null,
                $companyId,
                $salesOrder->branch_id
            );

            return $delivery->load([
                'salesOrder.customer',
                'warehouse',
                'creator',
                'items.product',
                'items.unit',
                'items.salesOrderItem',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Delivery updated successfully.',
            'data' => $delivery,
        ]);
    }

    public function dispatch(Request $request, string $id)
    {
        $request->validate([
            'entry_date' => ['nullable', 'date'],
        ]);

        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $delivery = DB::transaction(function () use (
            $id,
            $companyId,
            $request
        ) {
            $delivery = Delivery::query()
                ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId)
                        ->whereIn(
                            'branches.id',
                            auth()->user()->branches()->select('branches.id')
                        );
                })
                ->lockForUpdate()
                ->findOrFail($id);

            if ($delivery->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft deliveries can be dispatched.',
                ]);
            }

            $salesOrder = SalesOrder::query()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($delivery->sales_order_id);

            if (!in_array($salesOrder->status, ['approved', 'partially_delivered'])) {
                throw ValidationException::withMessages([
                    'sales_order' => 'Sales order must be approved or partially delivered.',
                ]);
            }

            $deliveryItems = $delivery->items()
                ->lockForUpdate()
                ->get();

            if ($deliveryItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Delivery has no items to dispatch.',
                ]);
            }

            $totalCogs = 0;

            foreach ($deliveryItems as $deliveryItem) {

                $baseQuantity = (float) $deliveryItem->base_quantity;

                // Lock stock balance
                $stockBalance = StockBalance::query()
                    ->where('warehouse_id', $delivery->warehouse_id)
                    ->where('product_id', $deliveryItem->product_id)
                    ->lockForUpdate()
                    ->first();

                if (!$stockBalance) {
                    throw ValidationException::withMessages([
                        'stock' => "Stock balance not found for product {$deliveryItem->product_id}.",
                    ]);
                }

                if (
                    (float) $stockBalance->on_hand_quantity < $baseQuantity ||
                    (float) $stockBalance->reserved_quantity < $baseQuantity
                ) {
                    throw ValidationException::withMessages([
                        'stock' => "Insufficient reserved or physical stock for product {$deliveryItem->product_id}.",
                    ]);
                }

                // Allocate stock from FIFO inventory batches.
                $remainingToAllocate = $baseQuantity;

                $fifoBatches = InventoryBatch::query()
                    ->where('warehouse_id', $delivery->warehouse_id)
                    ->where('product_id', $deliveryItem->product_id)
                    ->where('remaining_quantity', '>', 0)
                    ->orderBy('received_at')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($fifoBatches as $batch) {

                    if ($remainingToAllocate <= 0) {
                        break;
                    }

                    $availableQuantity = (float) $batch->remaining_quantity;

                    $allocatedQuantity = min(
                        $availableQuantity,
                        $remainingToAllocate
                    );

                    if ($allocatedQuantity <= 0) {
                        continue;
                    }

                    // Save original batch values for audit.
                    $oldBatchValues = $batch->getAttributes();

                    // Deduct allocated quantity from FIFO batch.
                    $batch->remaining_quantity = round(
                        $availableQuantity - $allocatedQuantity,
                        8
                    );

                    $batch->save();

                    // Record FIFO allocation against delivery item.
                    $batchAllocation = InventoryBatchAllocation::create([
                        'inventory_batch_id' => $batch->id,
                        'delivery_item_id' => $deliveryItem->id,
                        'allocated_quantity' => $allocatedQuantity,
                        'returned_quantity' => 0,
                        'unit_cost' => $batch->unit_cost,
                    ]);

                    $totalCogs += (
                        $allocatedQuantity * (float) $batch->unit_cost
                    );

                    // Audit batch quantity update.
                    $this->auditService->log(
                        $batch,
                        'updated',
                        $oldBatchValues,
                        $batch->getChanges(),
                        'FIFO batch quantity consumed through delivery dispatch.',
                        [],
                        null,
                        $companyId,
                        $salesOrder->branch_id
                    );

                    // Audit allocation creation.
                    $this->auditService->log(
                        $batchAllocation,
                        'created',
                        null,
                        $batchAllocation->getAttributes(),
                        'FIFO inventory batch allocated to delivery item.',
                        [],
                        null,
                        $companyId,
                        $salesOrder->branch_id
                    );

                    $remainingToAllocate = round(
                        $remainingToAllocate - $allocatedQuantity,
                        8
                    );
                }

                // Do not dispatch if FIFO batches cannot fulfill the quantity.
                if ($remainingToAllocate > 0) {
                    throw ValidationException::withMessages([
                        'stock' => "Insufficient FIFO batch quantity for product {$deliveryItem->product_id}.",
                    ]);
                }

                // Fetch active sales order reservations
                $reservations = StockReservation::query()
                    ->where('warehouse_id', $delivery->warehouse_id)
                    ->where('product_id', $deliveryItem->product_id)
                    ->where('reference_type', $salesOrder->getMorphClass())
                    ->where('reference_id', $salesOrder->id)
                    ->where('status', 'active')
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->get();

                $totalReserved = (float) $reservations->sum('quantity');

                if ($totalReserved < $baseQuantity) {
                    throw ValidationException::withMessages([
                        'reservation' => "Insufficient active reservation for product {$deliveryItem->product_id}.",
                    ]);
                }

                // Fulfill reservation
                $remainingToFulfill = $baseQuantity;

                foreach ($reservations as $reservation) {

                    if ($remainingToFulfill <= 0) {
                        break;
                    }

                    $oldReservationValues = $reservation->getAttributes();

                    $reservationQuantity = (float) $reservation->quantity;

                    $fulfilledQuantity = min(
                        $reservationQuantity,
                        $remainingToFulfill
                    );

                    $remainingReservation = round(
                        $reservationQuantity - $fulfilledQuantity,
                        8
                    );

                    if ($remainingReservation <= 0) {
                        $reservation->quantity = 0;
                        $reservation->status = 'fulfilled';
                    } else {
                        $reservation->quantity = $remainingReservation;
                    }

                    $reservation->save();

                    $this->auditService->log(
                        $reservation,
                        'fulfilled',
                        $oldReservationValues,
                        $reservation->getChanges(),
                        'Stock reservation fulfilled through delivery dispatch.',
                        [],
                        null,
                        $companyId,
                        $salesOrder->branch_id
                    );

                    $remainingToFulfill = round(
                        $remainingToFulfill - $fulfilledQuantity,
                        8
                    );
                }

                // Deduct physical and reserved stock
                $oldBalanceValues = $stockBalance->getAttributes();

                $stockBalance->on_hand_quantity = round(
                    (float) $stockBalance->on_hand_quantity - $baseQuantity,
                    8
                );

                $stockBalance->reserved_quantity = round(
                    (float) $stockBalance->reserved_quantity - $baseQuantity,
                    8
                );

                $stockBalance->save();

                // Create stock movement
                $stockMovement = StockMovement::create([
                    'warehouse_id' => $delivery->warehouse_id,
                    'product_id' => $deliveryItem->product_id,
                    'unit_id' => $deliveryItem->unit_id,
                    'movement_type' => 'sale',
                    'direction' => 'out',
                    'quantity' => $deliveryItem->quantity,
                    'conversion_factor' => $deliveryItem->conversion_factor,
                    'base_quantity' => $baseQuantity,
                    'balance_after' => $stockBalance->on_hand_quantity,
                    'reference_type' => $delivery->getMorphClass(),
                    'reference_id' => $delivery->id,
                    'notes' => "Stock dispatched against delivery {$delivery->delivery_number}.",
                    'created_by' => auth()->id(),
                ]);

                // Audit stock balance
                $this->auditService->log(
                    $stockBalance,
                    'updated',
                    $oldBalanceValues,
                    $stockBalance->getChanges(),
                    'Stock deducted through delivery dispatch.',
                    [],
                    null,
                    $companyId,
                    $salesOrder->branch_id
                );

                // Audit stock movement
                $this->auditService->log(
                    $stockMovement,
                    'created',
                    null,
                    $stockMovement->getAttributes(),
                    'Stock movement created through delivery dispatch.',
                    [],
                    null,
                    $companyId,
                    $salesOrder->branch_id
                );

                // Update sales order item delivered quantity
                /** @var SalesOrderItem $orderItem */
                $orderItem = SalesOrderItem::query()
                    ->where('id', $deliveryItem->sales_order_item_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldOrderItemValues = $orderItem->getAttributes();

                $orderItem->delivered_quantity = round(
                    (float) $orderItem->delivered_quantity + $baseQuantity,
                    8
                );

                $orderItem->save();

                $this->auditService->log(
                    $orderItem,
                    'updated',
                    $oldOrderItemValues,
                    $orderItem->getChanges(),
                    'Delivered quantity updated through delivery dispatch.',
                    [],
                    null,
                    $companyId,
                    $salesOrder->branch_id
                );
            }

            $totalCogs = round($totalCogs, 2);

            $this->createDeliveryCogsJournalEntry(
                $delivery,
                $salesOrder,
                $companyId,
                $totalCogs,
                entryDate: $request->input('entry_date')
            );

            // Update Sales Order status
            $salesOrder->load('items');

            $allDelivered = $salesOrder->items->every(function ($item) {
                return (float) $item->delivered_quantity >=
                    (float) $item->base_quantity;
            });

            $anyDelivered = $salesOrder->items->contains(function ($item) {
                return (float) $item->delivered_quantity > 0;
            });

            $oldOrderStatus = $salesOrder->status;

            $newOrderStatus = $allDelivered
                ? 'delivered'
                : ($anyDelivered ? 'partially_delivered' : 'approved');

            if ($oldOrderStatus !== $newOrderStatus) {

                $salesOrder->status = $newOrderStatus;
                $salesOrder->save();

                $salesOrder->statusHistories()->create([
                    'old_status' => $oldOrderStatus,
                    'new_status' => $newOrderStatus,
                    'changed_by' => auth()->id(),
                    'notes' => "Status updated after delivery {$delivery->delivery_number} dispatch.",
                ]);

                $this->auditService->log(
                    $salesOrder,
                    'status_changed',
                    ['status' => $oldOrderStatus],
                    ['status' => $newOrderStatus],
                    'Sales order status updated through delivery dispatch.',
                    [],
                    null,
                    $companyId,
                    $salesOrder->branch_id
                );
            }

            // Update Delivery status
            $oldDeliveryValues = $delivery->getAttributes();

            $delivery->status = 'dispatched';
            $delivery->dispatched_at = now();
            $delivery->save();

            $delivery->statusHistories()->create([
                'old_status' => 'draft',
                'new_status' => 'dispatched',
                'changed_by' => auth()->id(),
                'notes' => 'Delivery dispatched successfully.',
            ]);

            $this->auditService->log(
                $delivery,
                'dispatched',
                $oldDeliveryValues,
                $delivery->getChanges(),
                'Delivery dispatched successfully.',
                [],
                null,
                $companyId,
                $salesOrder->branch_id
            );

            return $delivery->load([
                'salesOrder.customer',
                'warehouse',
                'creator',
                'items.product',
                'items.unit',
                'statusHistories.changedBy',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Delivery dispatched successfully.',
            'data' => $delivery,
        ]);
    }

    private function createDeliveryCogsJournalEntry(
        Delivery $delivery,
        SalesOrder $salesOrder,
        string $companyId,
        float $totalCogs,
        ?string $entryDate = null
    ): JournalEntry {
        $totalCogs = round($totalCogs, 2);

        if ($totalCogs <= 0) {
            throw ValidationException::withMessages([
                'cogs' => 'Delivery COGS must be greater than zero.',
            ]);
        }

        $accounts = ChartOfAccount::where('company_id', $companyId)
            ->whereIn('code', ['5100', '1131'])
            ->where('status', true)
            ->get()
            ->keyBy('code');

        $cogsAccount = $accounts->get('5100');
        $inventoryAccount = $accounts->get('1131');

        if (!$cogsAccount || !$inventoryAccount) {
            throw ValidationException::withMessages([
                'accounts' => 'COGS or Inventory Control account is missing or inactive.',
            ]);
        }

        if (
            !$cogsAccount->is_postable ||
            $cogsAccount->is_control_account ||
            !$inventoryAccount->is_control_account ||
            !$inventoryAccount->is_postable
        ) {
            throw ValidationException::withMessages([
                'accounts' => 'COGS or Inventory Control account configuration is invalid.',
            ]);
        }

        return $this->journalEntryService->createAndPost(
            data: [
                'branch_id' => $salesOrder->branch_id,
                'reference_number' => $delivery->delivery_number,
                'description' => 'Cost of goods sold through delivery dispatch.',
                'lines' => [
                    [
                        'chart_of_account_id' => $cogsAccount->id,
                        'description' => 'Cost of goods sold.',
                        'debit' => $totalCogs,
                        'credit' => 0,
                    ],
                    [
                        'chart_of_account_id' => $inventoryAccount->id,
                        'description' => 'Inventory cost released through delivery.',
                        'debit' => 0,
                        'credit' => $totalCogs,
                    ],
                ],
            ],
            companyId: $companyId,
            source: $delivery,
            actor: auth()->user(),
            metadata: [
                'delivery_id' => $delivery->id,
                'delivery_number' => $delivery->delivery_number,
                'sales_order_id' => $salesOrder->id,
                'total_cogs' => $totalCogs,
            ],
            entryDate: $entryDate
        );
    }

    public function deliver(
        Request $request,
        string $id
    ) {
        $validated = $request->validate([
            'received_by_name' => [
                'required',
                'string',
                'max:255',
            ],
        ]);

        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $delivery = DB::transaction(function () use (
            $id,
            $validated,
            $companyId
        ) {
            $delivery = Delivery::query()
                ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId)
                        ->whereIn(
                            'branches.id',
                            auth()->user()->branches()->select('branches.id')
                        );
                })
                ->lockForUpdate()
                ->findOrFail($id);

            if ($delivery->status !== 'dispatched') {
                throw ValidationException::withMessages([
                    'status' => 'Only dispatched deliveries can be marked as delivered.',
                ]);
            }

            $salesOrder = $delivery->salesOrder;

            $oldValues = $delivery->getAttributes();

            $delivery->received_by_name = $validated['received_by_name'];
            $delivery->status = 'delivered';
            $delivery->delivered_at = now();
            $delivery->save();

            $delivery->statusHistories()->create([
                'old_status' => 'dispatched',
                'new_status' => 'delivered',
                'changed_by' => auth()->id(),
                'notes' => 'Delivery received by ' . $validated['received_by_name'],
            ]);

            $this->auditService->log(
                $delivery,
                'delivered',
                $oldValues,
                $delivery->getChanges(),
                'Delivery marked as delivered.',
                [],
                null,
                $companyId,
                $salesOrder->branch_id
            );

            return $delivery->load([
                'salesOrder.customer',
                'warehouse',
                'creator',
                'items.product',
                'items.unit',
                'statusHistories.changedBy',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Delivery marked as delivered successfully.',
            'data' => $delivery,
        ]);
    }

    public function cancel(string $id)
    {
        $companyId = auth()->user()
            ->branches()
            ->value('company_id');

        $delivery = DB::transaction(function () use (
            $id,
            $companyId
        ) {
            $delivery = Delivery::query()
                ->whereHas('salesOrder.branch', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId)
                        ->whereIn(
                            'branches.id',
                            auth()->user()->branches()->select('branches.id')
                        );
                })
                ->lockForUpdate()
                ->findOrFail($id);

            if ($delivery->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft deliveries can be cancelled.',
                ]);
            }

            $salesOrder = $delivery->salesOrder;

            $oldValues = $delivery->getAttributes();

            $delivery->status = 'cancelled';
            $delivery->save();

            $delivery->statusHistories()->create([
                'old_status' => 'draft',
                'new_status' => 'cancelled',
                'changed_by' => auth()->id(),
                'notes' => 'Draft delivery cancelled.',
            ]);

            $this->auditService->log(
                $delivery,
                'cancelled',
                $oldValues,
                $delivery->getChanges(),
                'Draft delivery cancelled.',
                [],
                null,
                $companyId,
                $salesOrder->branch_id
            );

            return $delivery->load([
                'salesOrder.customer',
                'warehouse',
                'items.product',
                'items.unit',
                'statusHistories.changedBy',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Delivery cancelled successfully.',
            'data' => $delivery,
        ]);
    }
}
