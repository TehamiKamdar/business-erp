<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\CustomerRefund;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use Illuminate\Http\Request;

class CustomerLedgerController extends Controller
{
    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    public function index(Request $request, string $customerId)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;
        $user = $request->user();

        $isCompanySuperAdmin = $user->roles()
            ->where('roles.company_id', $companyId)
            ->where('roles.slug', 'company-super-admin')
            ->exists();

        $customer = Customer::query()
            ->where('company_id', $companyId)
            ->findOrFail($customerId);

        $applyBranchFilter = function ($query) use (
            $isCompanySuperAdmin,
            $branch
        ) {
            if (!$isCompanySuperAdmin) {
                $query->where('branch_id', $branch->id);
            }

            return $query;
        };

        $transactions = collect();

        // Sales Invoices - Debit
        $invoices = $applyBranchFilter(
            SalesInvoice::query()
                ->where('customer_id', $customer->id)
                ->whereIn('status', [
                    'posted',
                    'partially_paid',
                    'paid',
                    'credited',
                ])
                ->with('branch')
        )->get();

        foreach ($invoices as $invoice) {
            $transactions->push([
                'date' => $invoice->invoice_date->toDateString(),
                'type' => 'sales_invoice',
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice',
                'branch_id' => $invoice->branch_id,
                'branch_name' => $invoice->branch?->name,
                'debit' => (float) $invoice->total_amount,
                'credit' => 0,
                'created_at' => $invoice->created_at,
                'id' => $invoice->id,
            ]);
        }

        // Customer Payments - Credit
        $payments = $applyBranchFilter(
            CustomerPayment::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'posted')
                ->with('branch')
        )->get();

        foreach ($payments as $payment) {
            $transactions->push([
                'date' => $payment->payment_date->toDateString(),
                'type' => 'customer_payment',
                'reference' => $payment->receipt_number,
                'description' => 'Customer Payment',
                'branch_id' => $payment->branch_id,
                'branch_name' => $payment->branch?->name,
                'debit' => 0,
                'credit' => (float) $payment->amount,
                'created_at' => $payment->created_at,
                'id' => $payment->id,
            ]);
        }

        // Sales Credit Notes - Credit
        $creditNotes = $applyBranchFilter(
            SalesCreditNote::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'posted')
                ->with('branch')
        )->get();

        foreach ($creditNotes as $creditNote) {
            $transactions->push([
                'date' => $creditNote->credit_note_date->toDateString(),
                'type' => 'sales_credit_note',
                'reference' => $creditNote->credit_note_number,
                'description' => 'Sales Credit Note',
                'branch_id' => $creditNote->branch_id,
                'branch_name' => $creditNote->branch?->name,
                'debit' => 0,
                'credit' => (float) $creditNote->total_amount,
                'created_at' => $creditNote->created_at,
                'id' => $creditNote->id,
            ]);
        }

        // Customer Refunds - Debit
        $refunds = $applyBranchFilter(
            CustomerRefund::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'posted')
                ->with('branch')
        )->get();

        foreach ($refunds as $refund) {
            $transactions->push([
                'date' => $refund->refund_date->toDateString(),
                'type' => 'customer_refund',
                'reference' => $refund->refund_number,
                'description' => 'Customer Refund',
                'branch_id' => $refund->branch_id,
                'branch_name' => $refund->branch?->name,
                'debit' => (float) $refund->amount,
                'credit' => 0,
                'created_at' => $refund->created_at,
                'id' => $refund->id,
            ]);
        }

        $transactions = $transactions
            ->sortBy(fn ($item) =>
                $item['date'] . ' ' .
                $item['created_at']->format('H:i:s.u') . ' ' .
                $item['id']
            )
            ->values();

        $openingBalance = $isCompanySuperAdmin
            ? (float) $customer->opening_balance
            : 0;

        $balance = $openingBalance;

        $ledger = collect();

        if ($isCompanySuperAdmin && $openingBalance != 0) {
            $ledger->push([
                'date' => null,
                'type' => 'opening_balance',
                'reference' => null,
                'description' => 'Opening Balance',
                'branch_id' => null,
                'branch_name' => null,
                'debit' => max($openingBalance, 0),
                'credit' => max(-$openingBalance, 0),
                'balance' => $balance,
            ]);
        }

        foreach ($transactions as $transaction) {
            $balance = round($balance + $transaction['debit'] - $transaction['credit'], 2);

            $transaction['balance'] = round($balance, 2);

            unset($transaction['created_at'], $transaction['id']);

            $ledger->push($transaction);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'customer' => $customer,
                'opening_balance' => $openingBalance,
                'total_debit' => round($ledger->sum('debit'), 2),
                'total_credit' => round($ledger->sum('credit'), 2),
                'closing_balance' => round($balance, 2),
                'transactions' => $ledger,
            ],
        ]);
    }

    public function outstandingInvoices(Request $request, string $customerId)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;
        $user = $request->user();

        $isCompanySuperAdmin = $user->roles()
            ->where('roles.company_id', $companyId)
            ->where('roles.slug', 'company-super-admin')
            ->exists();

        $customer = Customer::query()
            ->where('company_id', $companyId)
            ->findOrFail($customerId);

        $invoiceQuery = SalesInvoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['posted', 'partially_paid'])
            ->where('balance_amount', '>', 0)
            ->with('branch')
            ->orderBy('due_date')
            ->orderBy('invoice_date');

        if (!$isCompanySuperAdmin) {
            $invoiceQuery->where('branch_id', $branch->id);
        }

        $totalOutstanding = (clone $invoiceQuery)->sum('balance_amount');

        $invoices = $invoiceQuery->paginate(15);

        return response()->json([
            'success' => true,
            'data' => [
                'customer' => $customer,
                'total_outstanding' => round((float) $totalOutstanding, 2),
                'invoices' => $invoices,
            ],
        ]);
    }
}
