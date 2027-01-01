<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OpeningStock extends Model
{
    use HasUuids;

    protected $fillable = ['warehouse_id', 'opening_date', 'total_value', 'notes', 'created_by'];

    public function items()
    {
        return $this->hasMany(OpeningStockItem::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
