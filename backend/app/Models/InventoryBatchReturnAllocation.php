<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBatchReturnAllocation extends Model
{
    use HasUuids;

    protected $fillable = [
        'inventory_batch_allocation_id',
        'sales_return_item_id',
        'returned_quantity',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'returned_quantity' => 'decimal:8',
            'unit_cost' => 'decimal:8',
        ];
    }

    public function inventoryBatchAllocation(): BelongsTo
    {
        return $this->belongsTo(InventoryBatchAllocation::class);
    }

    public function salesReturnItem(): BelongsTo
    {
        return $this->belongsTo(SalesReturnItem::class);
    }
}
