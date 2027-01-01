<?php

namespace App\Http\Controllers\Api\Inventory;

use App\Http\Controllers\Controller;
use App\Models\{ChartOfAccount, InventoryBatch, OpeningStock, Product, ProductUnit, StockBalance, StockMovement, Warehouse};
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OpeningStockController extends Controller
{
    public function __construct(
        protected JournalEntryService $journalEntryService,
        protected AuditService $auditService
    ) {}

    private function branch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    public function index(Request $request)
    {
        $branchId = $this->branch($request)->id;

        return response()->json([
            'success' => true,
            'data' => OpeningStock::with('items', 'warehouse')
                ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $branchId))
                ->latest()
                ->paginate(20),
        ]);
    }

    public function store(Request $request)
    {
        $branch = $this->branch($request);
        $companyId = $branch->company_id;

        $data = $request->validate([
            'warehouse_id'       => ['required', 'uuid'],
            'opening_date'       => ['required', 'date'],
            'notes'              => ['nullable', 'string'],
            'items'              => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'uuid', 'distinct'],
            'items.*.unit_id'    => ['required', 'uuid'],
            'items.*.quantity'   => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost'  => ['required', 'numeric', 'gt:0'],
        ]);

        $opening = DB::transaction(function () use ($data, $branch, $companyId) {
            // warehouse lock: ek hi product ki opening do dafa na chale
            $warehouse = Warehouse::where('branch_id', $branch->id)
                ->whereKey($data['warehouse_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $opening = OpeningStock::create([
                'warehouse_id' => $warehouse->id,
                'opening_date' => $data['opening_date'],
                'notes'        => $data['notes'] ?? null,
                'created_by'   => auth()->id(),
            ]);

            $total = 0;

            foreach ($data['items'] as $row) {
                $product = Product::where('company_id', $companyId)
                    ->whereKey($row['product_id'])->first();
                abort_unless($product, 422, 'Invalid product.');

                $unit = ProductUnit::where('product_id', $product->id)
                    ->where('unit_id', $row['unit_id'])
                    ->where('status', 'active')->first();
                abort_unless($unit, 422, "Unit is not configured for product {$product->name}.");

                $hasHistory = StockMovement::where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)->exists();
                abort_if($hasHistory, 422,
                    "Opening stock is not allowed: {$product->name} already has stock history here.");

                $factor = (float) $unit->conversion_factor;
                $quantity = (float) $row['quantity'];
                $baseQuantity = round($quantity * $factor, 8);
                $baseCost = round((float) $row['unit_cost'] / $factor, 8);

                $item = $opening->items()->create([
                    'product_id'        => $product->id,
                    'unit_id'           => $unit->unit_id,
                    'quantity'          => $quantity,
                    'conversion_factor' => $factor,
                    'base_quantity'     => $baseQuantity,
                    'unit_cost'         => $row['unit_cost'],
                ]);

                DB::table('stock_balances')->insertOrIgnore([
                    'id' => (string) Str::uuid(),
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $product->id,
                    'on_hand_quantity' => 0,
                    'reserved_quantity' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $balance = StockBalance::where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()->firstOrFail();

                $balance->on_hand_quantity = (float) $balance->on_hand_quantity + $baseQuantity;
                $balance->save();

                InventoryBatch::create([
                    'warehouse_id'       => $warehouse->id,
                    'product_id'         => $product->id,
                    'received_quantity'  => $baseQuantity,
                    'remaining_quantity' => $baseQuantity,
                    'unit_cost'          => $baseCost,
                    'received_at'        => $data['opening_date'],
                ]);

                (new StockMovement())->forceFill([
                    'warehouse_id'      => $warehouse->id,
                    'product_id'        => $product->id,
                    'unit_id'           => $unit->unit_id,
                    'movement_type'     => 'opening_stock',
                    'direction'         => 'in',
                    'quantity'          => $quantity,
                    'conversion_factor' => $factor,
                    'base_quantity'     => $baseQuantity,
                    'balance_after'     => $balance->on_hand_quantity,
                    'reference_type'    => $opening->getMorphClass(),
                    'reference_id'      => $opening->id,
                    'created_by'        => auth()->id(),
                    'created_at'        => now(),
                ])->save();

                $total += round($baseQuantity * $baseCost, 2);
            }

            $total = round($total, 2);
            $opening->update(['total_value' => $total]);

            $accounts = ChartOfAccount::where('company_id', $companyId)
                ->whereIn('account_code', ['1131', '3300'])
                ->pluck('id', 'account_code');
            abort_unless($accounts->count() === 2, 422, 'Accounts 1131 and 3300 are required.');

            // Dr Inventory, Cr Opening Balance Equity
            $this->journalEntryService->createAndPost(
                data: [
                    'branch_id'   => $branch->id,
                    'description' => 'Opening stock',
                    'lines'       => [
                        ['chart_of_account_id' => $accounts['1131'], 'debit' => $total, 'credit' => 0],
                        ['chart_of_account_id' => $accounts['3300'], 'debit' => 0, 'credit' => $total],
                    ],
                ],
                companyId: $companyId,
                source: $opening,
                actor: auth()->user(),
                entryDate: $data['opening_date']
            );

            $this->auditService->log(
                $opening, 'created', null, $opening->toArray(), 'Opening stock posted.',
                [], auth()->user(), $companyId, $branch->id
            );

            return $opening;
        });

        return response()->json(['success' => true, 'data' => $opening->load('items')], 201);
    }
}
