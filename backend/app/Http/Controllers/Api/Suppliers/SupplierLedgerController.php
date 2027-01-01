<?php

namespace App\Http\Controllers\Api\Suppliers;

use App\Http\Controllers\Controller;
use App\Models\{Supplier, SupplierCreditNote, SupplierInvoice, SupplierPayment};
use Illuminate\Http\Request;

class SupplierLedgerController extends Controller
{
    public function index(Request $request, string $id)
    {
        $branch = $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');

        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to'   => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $supplier = Supplier::where('company_id', $branch->company_id)->findOrFail($id);

        // credit = humara udhaar barha, debit = kam hua
        $invoices = SupplierInvoice::where('supplier_id', $supplier->id)
            ->whereIn('status', ['posted', 'partially_paid', 'paid'])
            ->get()
            ->map(fn ($i) => $this->entry($i->invoice_date, $i->created_at,
                'invoice', $i->invoice_number, 0, $i->total_amount));

        $payments = SupplierPayment::where('supplier_id', $supplier->id)
            ->where('status', 'posted')
            ->get()
            ->map(fn ($p) => $this->entry($p->payment_date, $p->created_at,
                'payment', $p->payment_number, $p->total_amount, 0));

        $creditNotes = SupplierCreditNote::where('supplier_id', $supplier->id)
            ->where('status', '!=', 'cancelled')
            ->get()
            ->map(fn ($c) => $this->entry($c->credit_note_date, $c->created_at,
                'credit_note', $c->credit_note_number, $c->total_amount, 0));

        $all = collect()
            ->concat($invoices)
            ->concat($payments)
            ->concat($creditNotes)
            ->sortBy([['date', 'asc'], ['created_at', 'asc']])
            ->values();

        $from = isset($filters['from']) ? date('Y-m-d', strtotime($filters['from'])) : null;
        $to = isset($filters['to']) ? date('Y-m-d', strtotime($filters['to'])) : null;

        // 'from' se pehle ka sab opening balance mein
        $before = $from ? $all->where('date', '<', $from) : collect();
        $opening = round((float) $supplier->opening_balance
            + $before->sum('credit') - $before->sum('debit'), 2);

        $balance = $opening;

        $rows = $all
            ->when($from, fn ($c) => $c->where('date', '>=', $from))
            ->when($to, fn ($c) => $c->where('date', '<=', $to))
            ->map(function ($row) use (&$balance) {
                $balance = round($balance + $row['credit'] - $row['debit'], 2);
                unset($row['created_at']);

                return [...$row, 'balance' => $balance];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'supplier' => $supplier->only('id', 'supplier_code', 'name'),
                'opening_balance' => $opening,
                'total_debit' => round($rows->sum('debit'), 2),
                'total_credit' => round($rows->sum('credit'), 2),
                'closing_balance' => $balance,
                'entries' => $rows,
            ],
        ]);
    }

    private function entry($date, $createdAt, string $type, string $number, $debit, $credit): array
    {
        return [
            'date' => date('Y-m-d', strtotime((string) $date)),
            'created_at' => (string) $createdAt,
            'type' => $type,
            'reference' => $number,
            'debit' => (float) $debit,
            'credit' => (float) $credit,
        ];
    }
}
