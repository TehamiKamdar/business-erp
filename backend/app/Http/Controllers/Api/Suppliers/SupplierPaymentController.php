<?php

namespace App\Http\Controllers\Api\Suppliers;

use App\Http\Controllers\Controller;
use App\Models\CashBankAccount;
use App\Models\ChartOfAccount;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierPaymentController extends Controller
{
    public function __construct(
        protected JournalEntryService $journalEntryService,
        protected AuditService $auditService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function generatePaymentNumber(
        string $branchId,
        string $paymentDate
    ): string {
        $year = Carbon::parse($paymentDate)->format('Y');

        $prefix = "SP-{$year}-";

        $lastNumber = SupplierPayment::query()
            ->where('branch_id', $branchId)
            ->where('payment_number', 'like', $prefix . '%')
            ->orderByDesc('payment_number')
            ->value('payment_number');

        $lastSequence = $lastNumber
            ? (int) substr($lastNumber, strlen($prefix))
            : 0;

        return $prefix . str_pad(
            $lastSequence + 1,
            4,
            '0',
            STR_PAD_LEFT
        );
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $query = SupplierPayment::with([
            'supplier',
            'branch',
            'cashBankAccount',
            'paymentMethod',
            'creator',
        ])
            ->where('branch_id', $branch->id)
            ->whereHas('supplier', function ($supplierQuery) use ($companyId) {
                $supplierQuery->where('company_id', $companyId);
            });

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('payment_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('payment_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($supplierQuery) use ($search) {
                        $supplierQuery->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $payments = $query
            ->latest('payment_date')
            ->latest('created_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $payments,
        ]);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $payment = SupplierPayment::with([
            'supplier',
            'branch',
            'cashBankAccount',
            'paymentMethod',
            'creator',
            'allocations.supplierInvoice',
            'tradeIns.product',
            'tradeIns.warehouse',
            'tradeIns.unit',
            'cashBankTransaction',
        ])
            ->where('branch_id', $branch->id)
            ->whereHas('supplier', function ($supplierQuery) use ($companyId) {
                $supplierQuery->where('company_id', $companyId);
            })
            ->whereKey($id)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $payment,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'uuid', 'exists:suppliers,id'],
            'cash_bank_account_id' => ['nullable', 'uuid', 'exists:cash_bank_accounts,id'],
            'payment_method_id' => ['nullable', 'uuid', 'exists:payment_methods,id'],
            'payment_date' => ['required', 'date'],
            'cash_amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            // Supplier Payment Allocations
            'allocations' => ['nullable', 'array', 'min:1'],
            'allocations.*.supplier_invoice_id' => [
                'required',
                'uuid',
                'distinct',
                'exists:supplier_invoices,id',
            ],
            'allocations.*.allocated_amount' => [
                'required',
                'numeric',
                'gt:0',
            ],
            // Supplier Payment Trade-Ins
            'trade_ins' => ['nullable', 'array', 'min:1'],

            'trade_ins.*.item_type' => [
                'required',
                'in:stock,asset',
            ],

            'trade_ins.*.product_id' => [
                'nullable',
                'uuid',
                'exists:products,id',
            ],

            'trade_ins.*.warehouse_id' => [
                'nullable',
                'uuid',
                'exists:warehouses,id',
            ],

            'trade_ins.*.unit_id' => [
                'nullable',
                'uuid',
                'exists:units,id',
            ],

            'trade_ins.*.description' => [
                'nullable',
                'string',
                'max:255',
            ],

            'trade_ins.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'trade_ins.*.agreed_unit_value' => [
                'required',
                'numeric',
                'min:0',
            ],

            'trade_ins.*.notes' => [
                'nullable',
                'string',
            ],
        ]);

        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $supplier = Supplier::where('id', $validated['supplier_id'])
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->firstOrFail();

        $cashAmount = round((float) $validated['cash_amount'], 2);

        if ($cashAmount > 0) {
            $cashBankAccount = CashBankAccount::where(
                'id',
                $validated['cash_bank_account_id'] ?? null
            )
                ->where('company_id', $companyId)
                ->where(function ($query) use ($branch) {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branch->id);
                })
                ->where('status', true)
                ->first();

            if (!$cashBankAccount) {
                return response()->json([
                    'success' => false,
                    'message' => 'A valid active cash/bank account is required.',
                ], 422);
            }

            if (empty($validated['payment_method_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment method is required for cash/bank payment.',
                ], 422);
            }
        }

        $payment = DB::transaction(function () use (
            $validated,
            $supplier,
            $cashAmount,
            $branch
        ) {

            DB::table('branches')
                ->where('id', $branch->id)
                ->lockForUpdate()
                ->first();

            $paymentNumber = $this->generatePaymentNumber(
                $branch->id,
                $validated['payment_date']
            );

            $allocations = $validated['allocations'] ?? [];

            $totalAllocated = round(
                collect($allocations)->sum('allocated_amount'),
                2
            );

            if ($totalAllocated > $cashAmount) {
                abort(422, 'Allocated amount cannot exceed cash payment amount.');
            }

            $payment = SupplierPayment::create([
                'supplier_id' => $supplier->id,
                'branch_id' => $branch->id,
                'cash_bank_account_id' => $validated['cash_bank_account_id'] ?? null,
                'payment_method_id' => $validated['payment_method_id'] ?? null,
                'payment_number' => $paymentNumber,
                'payment_date' => $validated['payment_date'],
                'cash_amount' => $cashAmount,
                'trade_in_amount' => 0,
                'total_amount' => $cashAmount,
                'currency' => $validated['currency'] ?? 'PKR',
                'reference_number' => $validated['reference_number'] ?? null,
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($allocations as $allocation) {
                $invoice = SupplierInvoice::where(
                    'id',
                    $allocation['supplier_invoice_id']
                )
                    ->where('supplier_id', $supplier->id)
                    ->where('branch_id', $branch->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!in_array($invoice->status, ['posted', 'partially_paid'])) {
                    abort(422, 'Only posted or partially paid invoices can receive payments.');
                }

                $reservedAmount = SupplierPaymentAllocation::where(
                    'supplier_invoice_id',
                    $invoice->id
                )
                    ->whereHas('supplierPayment', function ($query) {
                        $query->where('status', 'draft');
                    })
                    ->sum('allocated_amount');

                $availableBalance = round(
                    (float) $invoice->balance_amount - (float) $reservedAmount,
                    2
                );

                $allocatedAmount = round(
                    (float) $allocation['allocated_amount'],
                    2
                );

                if ($allocatedAmount > $availableBalance) {
                    abort(
                        422,
                        "Allocation exceeds available balance for invoice {$invoice->invoice_number}."
                    );
                }

                SupplierPaymentAllocation::create([
                    'supplier_payment_id' => $payment->id,
                    'supplier_invoice_id' => $invoice->id,
                    'allocated_amount' => $allocatedAmount,
                ]);
            }

            return $payment;
        });

        return response()->json([
            'success' => true,
            'message' => 'Supplier payment draft created successfully.',
            'data' => $payment->load([
                'supplier',
                'branch',
                'cashBankAccount',
                'paymentMethod',
            ]),
        ], 201);
    }

    public function post(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $payment = DB::transaction(function () use ($id, $branch, $companyId) {
            $payment = SupplierPayment::where('branch_id', $branch->id)
                ->whereHas('supplier', fn ($q) => $q->where('company_id', $companyId))
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($payment->status === 'draft', 422, 'Only draft payments can be posted.');
            abort_unless($payment->cash_bank_account_id, 422, 'Cash or bank account is required.');

            $amount = round((float) $payment->total_amount, 2);
            abort_if($amount <= 0, 422, 'Payment amount must be greater than zero.');

            $account = CashBankAccount::where('company_id', $companyId)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
                ->where('currency', $payment->currency)
                ->where('status', true)
                ->whereKey($payment->cash_bank_account_id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(round((float) $account->current_balance, 2) < $amount, 422,
                'Insufficient balance in cash/bank account.');

            $cashGl = ChartOfAccount::where('company_id', $companyId)
                ->whereKey($account->chart_of_account_id)
                ->where('status', true)
                ->first();
            $payable = ChartOfAccount::where('company_id', $companyId)
                ->where('account_code', '2111')
                ->where('status', true)
                ->first();
            abort_unless($cashGl && $payable, 422, 'Cash/bank or payable account is missing.');

            $allocations = $payment->allocations()->lockForUpdate()->get();

            // bacha hua hissa advance / opening balance ki adaigi hai
            abort_if(round((float) $allocations->sum('allocated_amount'), 2) > $amount, 422,
                'Allocations exceed the payment amount.');

            foreach ($allocations as $allocation) {
                $invoice = SupplierInvoice::where('supplier_id', $payment->supplier_id)
                    ->where('branch_id', $branch->id)
                    ->whereIn('status', ['posted', 'partially_paid'])
                    ->whereKey($allocation->supplier_invoice_id)
                    ->lockForUpdate()
                    ->first();
                abort_unless($invoice, 422, 'An allocated invoice can no longer receive payment.');

                $paid = round((float) $allocation->allocated_amount, 2);
                abort_if($paid > round((float) $invoice->balance_amount, 2), 422,
                    "Allocation exceeds balance of invoice {$invoice->invoice_number}.");

                $oldStatus = $invoice->status;
                $remaining = round((float) $invoice->balance_amount - $paid, 2);

                $invoice->update([
                    'paid_amount'    => round((float) $invoice->paid_amount + $paid, 2),
                    'balance_amount' => $remaining,
                    'status'         => $remaining <= 0 ? 'paid' : 'partially_paid',
                ]);

                if ($oldStatus !== $invoice->status) {
                    $invoice->statusHistories()->create([
                        'old_status' => $oldStatus,
                        'new_status' => $invoice->status,
                        'changed_by' => auth()->id(),
                    ]);
                }
            }

            $newBalance = round((float) $account->current_balance - $amount, 2);
            $account->update(['current_balance' => $newBalance]);

            $account->transactions()->create([
                'branch_id'        => $branch->id,
                'transaction_date' => $payment->payment_date,
                'transaction_type' => 'supplier_payment',
                'direction'        => 'out',
                'amount'           => $amount,
                'currency'         => $payment->currency,
                'reference_type'   => $payment->getMorphClass(),
                'reference_id'     => $payment->id,
                'reference_number' => $payment->payment_number,
                'description'      => 'Supplier payment.',
                'balance_after'    => $newBalance,
                'created_by'       => auth()->id(),
                'posted_at'        => now(),
            ]);

            // Dr Accounts Payable, Cr Cash/Bank
            $this->journalEntryService->createAndPost(
                data: [
                    'branch_id'        => $branch->id,
                    'reference_number' => $payment->payment_number,
                    'description'      => 'Supplier payment.',
                    'lines'            => [
                        ['chart_of_account_id' => $payable->id, 'debit' => $amount, 'credit' => 0],
                        ['chart_of_account_id' => $cashGl->id, 'debit' => 0, 'credit' => $amount],
                    ],
                ],
                companyId: $companyId,
                source: $payment,
                actor: auth()->user(),
                entryDate: Carbon::parse($payment->payment_date)->toDateString()
            );

            $payment->update(['status' => 'posted', 'posted_at' => now()]);

            $this->auditService->log($payment, 'posted', ['status' => 'draft'],
                ['status' => 'posted'], 'Supplier payment posted.',
                [], auth()->user(), $companyId, $branch->id);

            return $payment;
        });

        return response()->json([
            'success' => true,
            'data' => $payment->load('supplier', 'allocations.supplierInvoice'),
        ]);
    }
}