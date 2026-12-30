<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierCreditNoteItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'supplier_credit_note_id',
        'purchase_return_item_id',
        'supplier_invoice_item_id',
        'quantity',
        'unit_cost',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'total_amount',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:8',
            'unit_cost' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    public function supplierCreditNote(): BelongsTo
    {
        return $this->belongsTo(SupplierCreditNote::class);
    }

    public function purchaseReturnItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturnItem::class);
    }

    public function supplierInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoiceItem::class);
    }
}
