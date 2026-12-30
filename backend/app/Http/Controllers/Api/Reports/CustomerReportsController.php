<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use App\Models\CustomerPayment;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerReportsController extends Controller
{
    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function isCompanySuperAdmin($user, string $companyId): bool
    {
        return $user->roles()
            ->where('roles.company_id', $companyId)
            ->where('roles.slug', 'company-super-admin')
            ->exists();
    }

    public function outstandingSummary(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;
        $user = $request->user();

        $isCompanySuperAdmin = $this->isCompanySuperAdmin(
            $user,
            $companyId
        );

        $query = SalesInvoice::query()
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as total_invoices'),
                DB::raw('SUM(balance_amount) as total_outstanding'),
                DB::raw("
                    SUM(
                        CASE
                            WHEN due_date < CURDATE()
                            THEN balance_amount
                            ELSE 0
                        END
                    ) as overdue_amount
                "),
                DB::raw("
                    SUM(
                        CASE
                            WHEN due_date >= CURDATE()
                            THEN balance_amount
                            ELSE 0
                        END
                    ) as current_outstanding
                "),
                DB::raw("
                    SUM(
                        CASE
                            WHEN due_date IS NULL
                            THEN balance_amount
                            ELSE 0
                        END
                    ) as no_due_date
                "),
            )
            ->whereIn('status', ['posted', 'partially_paid'])
            ->where('balance_amount', '>', 0)
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with('customer:id,customer_code,name')
            ->groupBy('customer_id');

        if (!$isCompanySuperAdmin) {
            $query->where('branch_id', $branch->id);
        }

        $reports = $query
            ->orderByDesc('total_outstanding')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'total_customers' => $reports->count(),
                'total_outstanding' => round(
                    (float) $reports->sum('total_outstanding'),
                    2
                ),
                'total_overdue' => round(
                    (float) $reports->sum('overdue_amount'),
                    2
                ),
                'total_current' => round(
                    (float) $reports->sum('current_outstanding'),
                    2
                ),
                'total_no_due_date' => round(
                    (float) $reports->sum('no_due_date'),
                    2
                ),
                'customers' => $reports,
            ],
        ]);
    }

    public function agingReport(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $isCompanySuperAdmin = $this->isCompanySuperAdmin(
            $request->user(),
            $companyId
        );

        $query = SalesInvoice::query()
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as total_invoices'),
                DB::raw('SUM(balance_amount) as total_outstanding'),
                DB::raw("
                    SUM(CASE
                        WHEN due_date >= CURDATE()
                        THEN balance_amount ELSE 0
                    END) as current_amount
                "),
                DB::raw("
                    SUM(CASE
                        WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 1 AND 30
                        THEN balance_amount ELSE 0
                    END) as overdue_1_30
                "),
                DB::raw("
                    SUM(CASE
                        WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 31 AND 60
                        THEN balance_amount ELSE 0
                    END) as overdue_31_60
                "),
                DB::raw("
                    SUM(CASE
                        WHEN DATEDIFF(CURDATE(), due_date) BETWEEN 61 AND 90
                        THEN balance_amount ELSE 0
                    END) as overdue_61_90
                "),
                DB::raw("
                    SUM(CASE
                        WHEN DATEDIFF(CURDATE(), due_date) > 90
                        THEN balance_amount ELSE 0
                    END) as overdue_90_plus
                "),
                DB::raw("
                    SUM(CASE
                        WHEN due_date IS NULL
                        THEN balance_amount ELSE 0
                    END) as no_due_date
                ")
            )
            ->whereIn('status', ['posted', 'partially_paid'])
            ->where('balance_amount', '>', 0)
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with('customer:id,customer_code,name')
            ->groupBy('customer_id');

        if (!$isCompanySuperAdmin) {
            $query->where('branch_id', $branch->id);
        }

        $reports = $query
            ->orderByDesc('total_outstanding')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'customers' => $reports,
                'total_outstanding' => round(
                    (float) $reports->sum('total_outstanding'),
                    2
                ),
            ],
        ]);
    }

    public function salesSummary(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $isCompanySuperAdmin = $this->isCompanySuperAdmin(
            $request->user(),
            $companyId
        );

        // Sales Invoices
        $invoiceQuery = SalesInvoice::query()
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as total_invoices'),
                DB::raw('SUM(subtotal) as gross_sales'),
                DB::raw('SUM(discount_amount) as total_discount'),
                DB::raw('SUM(tax_amount) as invoice_tax'),
                DB::raw('SUM(paid_amount) as lifetime_paid_amount'),
                DB::raw('SUM(balance_amount) as current_outstanding_balance')
            )
            ->whereIn('status', [
                'posted',
                'partially_paid',
                'paid',
                'credited',
            ])
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with('customer:id,customer_code,name')
            ->groupBy('customer_id');

        if (!empty($validated['from_date'])) {
            $invoiceQuery->whereDate(
                'invoice_date',
                '>=',
                $validated['from_date']
            );
        }

        if (!empty($validated['to_date'])) {
            $invoiceQuery->whereDate(
                'invoice_date',
                '<=',
                $validated['to_date']
            );
        }

        if (!$isCompanySuperAdmin) {
            $invoiceQuery->where('branch_id', $branch->id);
        }

        $invoices = $invoiceQuery->get()->keyBy('customer_id');

        // Sales Credit Notes
        $creditNoteQuery = SalesCreditNote::query()
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as total_credit_notes'),
                DB::raw('SUM(subtotal) as return_gross_amount'),
                DB::raw('SUM(discount_amount) as return_discount'),
                DB::raw('SUM(tax_amount) as return_tax')
            )
            ->where('status', 'posted')
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with('customer:id,customer_code,name')
            ->groupBy('customer_id');

        if (!empty($validated['from_date'])) {
            $creditNoteQuery->whereDate(
                'credit_note_date',
                '>=',
                $validated['from_date']
            );
        }

        if (!empty($validated['to_date'])) {
            $creditNoteQuery->whereDate(
                'credit_note_date',
                '<=',
                $validated['to_date']
            );
        }

        if (!$isCompanySuperAdmin) {
            $creditNoteQuery->where('branch_id', $branch->id);
        }

        $creditNotes = $creditNoteQuery->get()->keyBy('customer_id');

        // Combine customer-wise results
        $customerIds = $invoices->keys()
            ->merge($creditNotes->keys())
            ->unique();

        $reports = $customerIds->map(function ($customerId) use (
            $invoices,
            $creditNotes
        ) {
            $invoice = $invoices->get($customerId);
            $creditNote = $creditNotes->get($customerId);

            $customer = $invoice?->customer ?? $creditNote?->customer;

            $grossSales = (float) ($invoice?->gross_sales ?? 0);
            $totalDiscount = (float) ($invoice?->total_discount ?? 0);

            $salesReturns = (float) (
                ($creditNote?->return_gross_amount ?? 0)
                - ($creditNote?->return_discount ?? 0)
            );

            $netSales = $grossSales - $totalDiscount - $salesReturns;

            $netTax = (float) ($invoice?->invoice_tax ?? 0)
                - (float) ($creditNote?->return_tax ?? 0);

            return [
                'customer' => $customer,
                'total_invoices' => (int) ($invoice?->total_invoices ?? 0),
                'total_credit_notes' => (int) ($creditNote?->total_credit_notes ?? 0),
                'gross_sales' => round($grossSales, 2),
                'total_discount' => round($totalDiscount, 2),
                'sales_returns' => round($salesReturns, 2),
                'net_sales' => round($netSales, 2),
                'net_tax' => round($netTax, 2),
                'lifetime_paid_amount' => round(
                    (float) ($invoice?->lifetime_paid_amount ?? 0),
                    2
                ),
                'current_outstanding_balance' => round(
                    (float) ($invoice?->current_outstanding_balance ?? 0),
                    2
                ),
            ];
        })
        ->sortByDesc('net_sales')
        ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'total_customers' => $reports->count(),
                'total_invoices' => (int) $reports->sum('total_invoices'),
                'total_credit_notes' => (int) $reports->sum('total_credit_notes'),
                'gross_sales' => round($reports->sum('gross_sales'), 2),
                'total_discount' => round($reports->sum('total_discount'), 2),
                'sales_returns' => round($reports->sum('sales_returns'), 2),
                'net_sales' => round($reports->sum('net_sales'), 2),
                'net_tax' => round($reports->sum('net_tax'), 2),
                'lifetime_paid_amount' => round(
                    $reports->sum('lifetime_paid_amount'),
                    2
                ),
                'current_outstanding_balance' => round(
                    $reports->sum('current_outstanding_balance'),
                    2
                ),
                'customers' => $reports,
            ],
        ]);
    }

    public function paymentHistory(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'customer_id' => ['nullable', 'uuid'],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $isCompanySuperAdmin = $this->isCompanySuperAdmin(
            $request->user(),
            $companyId
        );

        $query = CustomerPayment::query()
            ->where('status', 'posted')
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with([
                'customer:id,customer_code,name',
                'branch:id,name',
                'paymentMethod',
                'cashBankAccount',
            ]);

        if (!empty($validated['customer_id'])) {
            $query->where('customer_id', $validated['customer_id']);
        }

        if (!empty($validated['from_date'])) {
            $query->whereDate('payment_date', '>=', $validated['from_date']);
        }

        if (!empty($validated['to_date'])) {
            $query->whereDate('payment_date', '<=', $validated['to_date']);
        }

        if (!$isCompanySuperAdmin) {
            $query->where('branch_id', $branch->id);
        }

        $totalAmount = (clone $query)->sum('amount');

        $payments = $query
            ->orderByDesc('payment_date')
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => [
                'total_payments' => $payments->total(),
                'total_amount' => round((float) $totalAmount, 2),
                'payments' => $payments,
            ],
        ]);
    }

    public function topCustomers(Request $request)
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $isCompanySuperAdmin = $this->isCompanySuperAdmin(
            $request->user(),
            $companyId
        );

        $query = SalesInvoice::query()
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as total_invoices'),
                DB::raw('SUM(total_amount) as invoiced_amount'),
                DB::raw('SUM(paid_amount) as lifetime_paid_amount'),
                DB::raw('SUM(balance_amount) as current_outstanding_balance')
            )
            ->whereIn('status', [
                'posted',
                'partially_paid',
                'paid',
                'credited',
            ])
            ->whereHas('customer', function ($customerQuery) use ($companyId) {
                $customerQuery->where('company_id', $companyId);
            })
            ->with('customer:id,customer_code,name')
            ->groupBy('customer_id');

        if (!empty($validated['from_date'])) {
            $query->whereDate('invoice_date', '>=', $validated['from_date']);
        }

        if (!empty($validated['to_date'])) {
            $query->whereDate('invoice_date', '<=', $validated['to_date']);
        }

        if (!$isCompanySuperAdmin) {
            $query->where('branch_id', $branch->id);
        }

        $customers = $query
            ->orderByDesc('invoiced_amount')
            ->limit($validated['limit'] ?? 10)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'customers' => $customers,
            ],
        ]);
    }
}
