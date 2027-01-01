<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockReportsController extends Controller
{
    public function onHand(Request $request)
    {
        $branch = $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');

        $filters = $request->validate([
            'warehouse_id' => ['nullable', 'uuid'],
            'search'       => ['nullable', 'string', 'max:100'],
            'low_stock'    => ['nullable', 'boolean'],
            'per_page'     => ['nullable', 'integer', 'between:1,200'],
        ]);

        // FIFO batches se stock ki qeemat
        $values = DB::table('inventory_batches')
            ->select('warehouse_id', 'product_id')
            ->selectRaw('SUM(remaining_quantity * unit_cost) AS stock_value')
            ->groupBy('warehouse_id', 'product_id');

        $query = DB::table('stock_balances as sb')
            ->join('warehouses as w', 'w.id', '=', 'sb.warehouse_id')
            ->join('products as p', 'p.id', '=', 'sb.product_id')
            ->leftJoinSub($values, 'v', fn ($join) => $join
                ->on('v.warehouse_id', '=', 'sb.warehouse_id')
                ->on('v.product_id', '=', 'sb.product_id'))
            ->where('w.branch_id', $branch->id)
            ->where('p.company_id', $branch->company_id)
            ->when($filters['warehouse_id'] ?? null,
                fn ($q, $id) => $q->where('sb.warehouse_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(function ($w) use ($term) {
                $like = '%'.mb_strtolower($term).'%';
                $w->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(p.sku) LIKE ?', [$like]);
            }))
            ->when($request->boolean('low_stock'),
                fn ($q) => $q->whereRaw('(sb.on_hand_quantity - sb.reserved_quantity) <= p.reorder_level'));

        $totalValue = (float) (clone $query)->sum('v.stock_value');

        $rows = $query
            ->select(
                'p.id as product_id', 'p.name', 'p.sku', 'p.reorder_level',
                'w.id as warehouse_id', 'w.name as warehouse',
                'sb.on_hand_quantity', 'sb.reserved_quantity'
            )
            ->selectRaw('(sb.on_hand_quantity - sb.reserved_quantity) AS available_quantity')
            ->selectRaw('COALESCE(v.stock_value, 0) AS stock_value')
            ->orderBy('p.name')
            ->orderBy('w.name')
            ->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'success' => true,
            'total_stock_value' => round($totalValue, 2),
            'data' => $rows,
        ]);
    }
}
