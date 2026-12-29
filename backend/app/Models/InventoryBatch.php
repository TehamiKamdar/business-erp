<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBatch extends Model
{
    use HasUuids;

    protected $fillable = [
        'warehouse_id',
        'product_id',
        'goods_receipt_item_id',
        'received_quantity',
        'remaining_quantity',
        'unit_cost',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'received_quantity' => 'decimal:8',
            'remaining_quantity' => 'decimal:8',
            'unit_cost' => 'decimal:8',
            'received_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function goodsReceiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function allocations()
    {
        return $this->hasMany(InventoryBatchAllocation::class);
    }
}
