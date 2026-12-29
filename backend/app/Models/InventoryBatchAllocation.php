<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBatchAllocation extends Model
{
    use HasUuids;

    protected $fillable = [
        'inventory_batch_id',
        'delivery_item_id',
        'allocated_quantity',
        'returned_quantity',
        'unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'allocated_quantity' => 'decimal:8',
            'returned_quantity' => 'decimal:8',
            'unit_cost' => 'decimal:8',
        ];
    }

    public function inventoryBatch(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class);
    }

    public function deliveryItem(): BelongsTo
    {
        return $this->belongsTo(DeliveryItem::class);
    }

    public function returnAllocations()
    {
        return $this->hasMany(InventoryBatchReturnAllocation::class);
    }
}
