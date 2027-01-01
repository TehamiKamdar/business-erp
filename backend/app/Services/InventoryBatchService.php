<?php

namespace App\Services;

use App\Models\InventoryBatch;

class InventoryBatchService
{
    /**
     * Adjustment ke difference (base unit) ko batches par lagata hai.
     * Return: stock value mein tabdeeli (+ izafa, - kami).
     * DB transaction ke andar call karein.
     */
    public function applyDifference(
        string $warehouseId,
        string $productId,
        float $difference,
        string $productName
    ): float {
        return $difference > 0
            ? $this->increase($warehouseId, $productId, $difference, $productName)
            : $this->decrease($warehouseId, $productId, abs($difference), $productName);
    }

    private function increase(string $warehouseId, string $productId, float $quantity, string $name): float
    {
        // sab se nayi batch ki cost
        $cost = InventoryBatch::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->orderByDesc('received_at')
            ->value('unit_cost');

        abort_if($cost === null, 422, "No cost history for product: {$name}.");

        InventoryBatch::create([
            'warehouse_id'       => $warehouseId,
            'product_id'         => $productId,
            'received_quantity'  => $quantity,
            'remaining_quantity' => $quantity,
            'unit_cost'          => $cost,
            'received_at'        => now(),
        ]);

        return round($quantity * (float) $cost, 2);
    }

    private function decrease(string $warehouseId, string $productId, float $quantity, string $name): float
    {
        $batches = InventoryBatch::where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $left = $quantity;
        $value = 0;

        foreach ($batches as $batch) {
            if ($left <= 0) {
                break;
            }

            $take = min($left, (float) $batch->remaining_quantity);

            $batch->remaining_quantity = round((float) $batch->remaining_quantity - $take, 8);
            $batch->save();

            $value += $take * (float) $batch->unit_cost;
            $left = round($left - $take, 8);
        }

        abort_if($left > 0, 422, "Not enough batch stock for product: {$name}.");

        return -round($value, 2);
    }
}
