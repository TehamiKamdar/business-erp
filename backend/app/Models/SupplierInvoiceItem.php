<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class SupplierInvoiceItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'supplier_invoice_id',
        'goods_receipt_item_id',
        'product_id',
        'unit_id',
        'quantity',
        'unit_cost',
        'discount_amount',
        'tax_amount',
        'total_amount',
        'is_removed',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:8',
            'unit_cost' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'is_removed' => 'boolean',
        ];
    }

    public function supplierInvoice()
    {
        return $this->belongsTo(SupplierInvoice::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function goodsReceiptItem()
    {
        return $this->belongsTo(GoodsReceiptItem::class);
    }

    public function supplierCreditNoteItems()
    {
        return $this->hasMany(SupplierCreditNoteItem::class);
    }
}
