<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OpeningStockItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'opening_stock_id', 'product_id', 'unit_id', 'quantity',
        'conversion_factor', 'base_quantity', 'unit_cost',
    ];
}
