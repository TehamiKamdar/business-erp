<?php

namespace App\Http\Controllers\Api\Sales;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\CashBankAccount;
use App\Models\ChartOfAccount;
use App\Models\CustomerRefund;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerRefundController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
        protected JournalEntryService $journalEntryService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function generateRefundNumber(
        string $branchId,
        string $refundDate
    ): string {
        $year = Carbon::parse($refundDate)->format('Y');

        $prefix = "CRF-{$year}-";

        $lastRefund = CustomerRefund::query()
            ->where('branch_id', $branchId)
            ->where('refund_number', 'like', $prefix . '%')
            ->orderByDesc('refund_number')
            ->value('refund_number');

        $sequence = 1;

        if (
            $lastRefund &&
            preg_match('/^CRF-\d{4}-(\d+)$/', $lastRefund, $matches)
        ) {
            $sequence = ((int) $matches[1]) + 1;
        }

        do {
            $refundNumber = $prefix . str_pad(
                (string) $sequence,
                4,
                '0',
                STR_PAD_LEFT
            );

            $exists = CustomerRefund::query()
                ->where('branch_id', $branchId)
                ->where('refund_number', $refundNumber)
                ->exists();

            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $refundNumber;
    }

    public function index(Request $request)
    {
        $branch = $this->currentBranch($request);

        $refunds = CustomerRefund::query()
            ->where('branch_id', $branch->id)
            ->with([
                'customer',
                'salesCreditNote',
                'cashBankAccount',
                'creator',
                'poster',
            ])
            ->latest()
            ->paginate(15);

        return response()->json($refunds);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'sales_credit_note_id' => ['required', 'uuid'],
            'cash_bank_account_id' => ['required', 'uuid'],
            'refund_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        $refund = DB::transaction(function () use (
            $validated,
            $branch,
            $companyId
        ) {
            $creditNote = SalesCreditNote::where('branch_id', $branch->id)
                ->whereKey($validated['sales_credit_note_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($creditNote->status !== 'posted') {
                abort(422, 'Only posted credit notes can be refunded.');
            }

            $account = CashBankAccount::where('company_id', $companyId)
                ->where(function ($query) use ($branch) {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branch->id);
                })
                ->where('status', true)
                ->whereKey($validated['cash_bank_account_id'])
                ->firstOrFail();

            $invoice = SalesInvoice::where('branch_id', $branch->id)
                ->whereHas('customer', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->findOrFail($creditNote->sales_invoice_id);

            if ($account->currency !== $invoice->currency) {
                abort(422, 'Cash/bank account currency does not match invoice currency.');
            }

            $existingDraftRefunds = CustomerRefund::where(
                'sales_credit_note_id',
                $creditNote->id
            )
                ->where('status', 'draft')
                ->sum('amount');

            $availableAmount = round(
                (float) $creditNote->remaining_amount
                - (float) $existingDraftRefunds,
                2
            );

            $refundAmount = round((float) $validated['amount'], 2);

            if ($refundAmount > $availableAmount) {
                abort(422, 'Refund amount exceeds the available credit note balance.');
            }

            $refund = CustomerRefund::create([
                'customer_id' => $creditNote->customer_id,
                'sales_credit_note_id' => $creditNote->id,
                'cash_bank_account_id' => $account->id,
                'branch_id' => $branch->id,
                'refund_number' => $this->generateRefundNumber(
                    $branch->id,
                    $validated['refund_date']
                ),
                'refund_date' => $validated['refund_date'],
                'amount' => $refundAmount,
                'status' => 'draft',
                'reference_number' => $validated['reference_number'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $this->auditService->log(
                $refund,
                'created',
                [],
                $refund->getAttributes(),
                'Customer refund draft created.'
            );

            return $refund;
        });

        return response()->json([
            'message' => 'Customer refund draft created successfully.',
            'data' => $refund->load([
                'customer',
                'salesCreditNote',
                'cashBankAccount',
                'branch',
            ]),
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $refund = CustomerRefund::query()
            ->where('branch_id', $branch->id)
            ->with([
                'customer',
                'salesCreditNote.salesInvoice',
                'cashBankAccount',
                'creator',
                'poster',
            ])
            ->findOrFail($id);

        return response()->json($refund);
    }

    public function cancel(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $user = Auth::user();

        return DB::transaction(function () use ($branch, $user, $id) {
            $refund = CustomerRefund::query()
                ->where('branch_id', $branch->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($refund->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft customer refunds can be cancelled.',
                ]);
            }

            $refund->update([
                'status' => 'cancelled',
            ]);

            $this->auditService->log(
                $refund,
                'cancelled',
                [],
                ['status' => 'cancelled']
            );

            return response()->json([
                'message' => 'Customer refund cancelled successfully.',
                'refund' => $refund->fresh(),
            ]);
        });
    }

    public function post(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $refund = DB::transaction(function () use ($id, $branch, $companyId) {

            $refund = CustomerRefund::where('branch_id', $branch->id)
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($refund->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft customer refunds can be posted.',
                ]);
            }

            $creditNote = SalesCreditNote::where('branch_id', $branch->id)
                ->whereKey($refund->sales_credit_note_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($creditNote->status !== 'posted') {
                throw ValidationException::withMessages([
                    'sales_credit_note_id' => 'Only posted credit notes can be refunded.',
                ]);
            }

            $invoice = SalesInvoice::where('branch_id', $branch->id)
                ->whereHas('customer', function ($query) use ($companyId) {
                    $query->where('company_id', $companyId);
                })
                ->whereKey($creditNote->sales_invoice_id)
                ->firstOrFail();

            if ($invoice->customer_id !== $refund->customer_id) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Refund customer does not match the credit note.',
                ]);
            }

            $amount = round((float) $refund->amount, 2);

            abort_if(
                $amount <= 0,
                422,
                'Customer refund amount must be greater than zero.'
            );

            // Check remaining refundable credit.
            $otherDraftRefunds = CustomerRefund::where(
                'sales_credit_note_id',
                $creditNote->id
            )
                ->where('status', 'draft')
                ->where('id', '!=', $refund->id)
                ->sum('amount');

            $availableAmount = round(
                (float) $creditNote->remaining_amount
                - (float) $otherDraftRefunds,
                2
            );

            if ($amount > $availableAmount) {
                throw ValidationException::withMessages([
                    'amount' => 'Refund amount exceeds the remaining credit note balance.',
                ]);
            }

            // Lock and validate cash/bank account.
            $account = CashBankAccount::where('company_id', $companyId)
                ->where(function ($query) use ($branch) {
                    $query->whereNull('branch_id')
                        ->orWhere('branch_id', $branch->id);
                })
                ->where('currency', $invoice->currency)
                ->where('status', true)
                ->whereKey($refund->cash_bank_account_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($account->current_balance < $amount) {
                throw ValidationException::withMessages([
                    'cash_bank_account_id' => 'Insufficient cash/bank balance for this refund.',
                ]);
            }

            // Prevent duplicate cash/bank transaction.
            $existingTransaction = $account->transactions()
                ->where('reference_type', $refund->getMorphClass())
                ->where('reference_id', $refund->id)
                ->exists();

            if ($existingTransaction) {
                throw ValidationException::withMessages([
                    'refund' => 'A cash/bank transaction already exists for this refund.',
                ]);
            }

            // Validate mapped Cash/Bank chart of account.
            $cashAccount = ChartOfAccount::where('company_id', $companyId)
                ->whereKey($account->chart_of_account_id)
                ->where('status', true)
                ->first();

            abort_unless(
                $cashAccount !== null &&
                $cashAccount->is_control_account === false &&
                $cashAccount->account_type === 'asset' &&
                $cashAccount->normal_balance === 'debit',
                422,
                'Mapped cash/bank chart of account is invalid or inactive.'
            );

            // Validate Accounts Receivable Control account.
            $receivableAccount = ChartOfAccount::where('company_id', $companyId)
                ->where('account_code', '1121')
                ->where('status', true)
                ->where('is_control_account', true)
                ->first();

            abort_unless(
                $receivableAccount !== null,
                422,
                'Accounts Receivable Control account is missing or inactive.'
            );

            // Decrease cash/bank balance.
            $oldAccountValues = $account->getOriginal();

            $newAccountBalance = round(
                (float) $account->current_balance - $amount,
                2
            );

            $account->update([
                'current_balance' => $newAccountBalance,
            ]);

            $this->auditService->log(
                $account,
                'updated',
                $oldAccountValues,
                $account->getAttributes(),
                'Cash/bank balance decreased through customer refund posting.',
                [
                    'customer_refund_id' => $refund->id,
                ],
                null,
                $companyId,
                $refund->branch_id
            );

            // Create outgoing cash/bank transaction.
            $transaction = $account->transactions()->create([
                'branch_id' => $refund->branch_id,
                'transaction_date' => $refund->refund_date,
                'transaction_type' => 'customer_refund',
                'direction' => 'out',
                'amount' => $amount,
                'currency' => $invoice->currency,
                'reference_type' => $refund->getMorphClass(),
                'reference_id' => $refund->id,
                'reference_number' => $refund->refund_number,
                'description' => 'Customer credit note refund paid.',
                'balance_after' => $newAccountBalance,
                'created_by' => Auth::id(),
                'posted_at' => now(),
            ]);

            $this->auditService->log(
                $transaction,
                'created',
                null,
                $transaction->getAttributes(),
                'Customer refund transaction created.',
                [],
                null,
                $companyId,
                $refund->branch_id
            );

            // Update Credit Note refundable balance.
            $oldCreditNoteValues = $creditNote->getOriginal();

            $newRefundedAmount = round(
                (float) $creditNote->refunded_amount + $amount,
                2
            );

            $newRemainingAmount = round(
                (float) $creditNote->remaining_amount - $amount,
                2
            );

            $creditNote->update([
                'refunded_amount' => $newRefundedAmount,
                'remaining_amount' => max(0, $newRemainingAmount),
            ]);

            $this->auditService->log(
                $creditNote,
                'updated',
                $oldCreditNoteValues,
                $creditNote->getAttributes(),
                'Credit note refundable balance updated through customer refund.',
                [
                    'customer_refund_id' => $refund->id,
                ],
                null,
                $companyId,
                $refund->branch_id
            );

            // Prepare Journal Entry.
            $lines = [
                [
                    'chart_of_account_id' => $receivableAccount->id,
                    'description' => 'Customer credit note refund.',
                    'debit' => $amount,
                    'credit' => 0,
                ],
                [
                    'chart_of_account_id' => $cashAccount->id,
                    'description' => 'Cash/bank refund paid to customer.',
                    'debit' => 0,
                    'credit' => $amount,
                ],
            ];

            $journalEntry = $this->journalEntryService->createAndPost(
                data: [
                    'branch_id' => $refund->branch_id,
                    'reference_number' => $refund->refund_number,
                    'description' => 'Customer refund paid.',
                    'lines' => $lines,
                ],
                companyId: $companyId,
                source: $refund,
                actor: Auth::user(),
                metadata: [
                    'customer_refund_id' => $refund->id,
                    'sales_credit_note_id' => $creditNote->id,
                    'cash_bank_account_id' => $account->id,
                    'cash_bank_transaction_id' => $transaction->id,
                ],
                entryDate: Carbon::parse($refund->refund_date)->toDateString()
            );

            // Mark refund as posted.
            $oldRefundValues = $refund->getOriginal();

            $refund->update([
                'status' => 'posted',
                'posted_by' => Auth::id(),
                'posted_at' => now(),
            ]);

            $this->auditService->log(
                $refund,
                'posted',
                $oldRefundValues,
                $refund->getAttributes(),
                'Customer refund posted successfully.',
                [
                    'cash_bank_transaction_id' => $transaction->id,
                    'journal_entry_id' => $journalEntry->id,
                ],
                null,
                $companyId,
                $refund->branch_id
            );

            return $refund;
        });

        return response()->json([
            'message' => 'Customer refund posted successfully.',
            'data' => $refund->load([
                'customer',
                'salesCreditNote',
                'cashBankAccount.chartOfAccount',
                'creator',
                'poster',
            ]),
            'journal_entry' => JournalEntry::where('company_id', $companyId)
                ->where('source_type', $refund->getMorphClass())
                ->where('source_id', $refund->id)
                ->with('lines.account')
                ->first(),
        ]);
    }
}
