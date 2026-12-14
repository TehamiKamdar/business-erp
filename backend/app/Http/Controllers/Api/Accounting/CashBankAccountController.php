<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\CashBankAccount;
use App\Models\ChartOfAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Models\JournalEntry;
use App\Models\FiscalYear;
use App\Models\AccountingPeriod;
use App\Models\CashBankTransaction;
use App\Services\AuditService;
use Carbon\Carbon;

class CashBankAccountController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique()
            ->values();

        abort_if($companyIds->count() !== 1, 403, 'Company context not found.');

        return $companyIds->first();
    }

    private function branchIds()
    {
        return auth()->user()
            ->branches()
            ->pluck('branches.id');
    }


    public function openingBalance(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'cash_account_id' => ['required', 'uuid'],
            'cash_amount' => ['required', 'numeric', 'min:0'],
            'bank_account_id' => [
                'required',
                'uuid',
                'different:cash_account_id',
            ],
            'bank_amount' => ['required', 'numeric', 'min:0'],
            'opening_date' => ['required', 'date'],
            'fiscal_year_id' => ['required', 'uuid'],
            'accounting_period_id' => ['required', 'uuid'],
        ]);

        $cashAmount = round((float) $validated['cash_amount'], 2);
        $bankAmount = round((float) $validated['bank_amount'], 2);

        $totalAmount = round($cashAmount + $bankAmount, 2);

        abort_if(
            $totalAmount <= 0,
            422,
            'Opening balance total must be greater than zero.'
        );

        return DB::transaction(function () use (
            $companyId,
            $validated,
            $cashAmount,
            $bankAmount,
            $totalAmount
        ) {

            // 1. Lock company to prevent concurrent opening balance requests.

            DB::table('companies')
                ->where('id', $companyId)
                ->lockForUpdate()
                ->first();

            // 2. Prevent duplicate company opening balance.

            $sourceType = (new \App\Models\Company())->getMorphClass();

            $existingEntry = JournalEntry::where('company_id', $companyId)
                ->where('source_type', $sourceType)
                ->where('source_id', $companyId)
                ->exists();

            abort_if(
                $existingEntry,
                422,
                'Company opening balance has already been posted.'
            );

            // 3. Lock and validate cash account.

            $cashAccount = CashBankAccount::where('company_id', $companyId)
                ->whereNull('branch_id')
                ->where('account_type', 'cash')
                ->where('status', true)
                ->where('chart_of_account_id', function ($query) use ($companyId) {
                    $query->select('id')
                        ->from('chart_of_accounts')
                        ->where('company_id', $companyId)
                        ->where('account_code', '1112');
                })
                ->lockForUpdate()
                ->findOrFail($validated['cash_account_id']);

            // 4. Lock and validate bank account.

            $bankAccount = CashBankAccount::where('company_id', $companyId)
                ->whereNull('branch_id')
                ->where('account_type', 'bank')
                ->where('status', true)
                ->where('chart_of_account_id', function ($query) use ($companyId) {
                    $query->select('id')
                        ->from('chart_of_accounts')
                        ->where('company_id', $companyId)
                        ->where('account_code', '1113');
                })
                ->lockForUpdate()
                ->findOrFail($validated['bank_account_id']);

            // 5. Prevent existing balances or transactions.

            abort_if(
                (float) $cashAccount->opening_balance != 0 ||
                (float) $cashAccount->current_balance != 0 ||
                (float) $bankAccount->opening_balance != 0 ||
                (float) $bankAccount->current_balance != 0 ||
                $cashAccount->transactions()->exists() ||
                $bankAccount->transactions()->exists(),
                422,
                'Cash or bank account already contains transactions or balances.'
            );

            // 6. Validate account currencies.

            abort_if(
                $cashAccount->currency !== $bankAccount->currency,
                422,
                'Cash and bank accounts must use the same currency.'
            );

            // 7. Validate fiscal year.

            $openingDate = \Carbon\Carbon::parse(
                $validated['opening_date']
            )->toDateString();

            $fiscalYear = FiscalYear::where('company_id', $companyId)
                ->where('status', 'open')
                ->where('id', $validated['fiscal_year_id'])
                ->whereDate('start_date', '<=', $openingDate)
                ->whereDate('end_date', '>=', $openingDate)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $fiscalYear !== null,
                422,
                'No valid open fiscal year found for the opening date.'
            );

            // 8. Validate accounting period.

            $period = AccountingPeriod::where(
                'fiscal_year_id',
                $fiscalYear->id
            )
                ->where('id', $validated['accounting_period_id'])
                ->where('status', 'open')
                ->whereDate('start_date', '<=', $openingDate)
                ->whereDate('end_date', '>=', $openingDate)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $period !== null,
                422,
                'No valid open accounting period found for the opening date.'
            );

            // 9. Get required chart of accounts.

            $accounts = ChartOfAccount::where('company_id', $companyId)
                ->whereIn('account_code', ['1112', '1113', '3100'])
                ->where('status', true)
                ->get()
                ->keyBy('account_code');

            abort_unless(
                $accounts->has('1112') &&
                $accounts->has('1113') &&
                $accounts->has('3100'),
                422,
                'Cash, Bank or Owner Capital account is missing or inactive.'
            );

            $cashGL = $accounts->get('1112');
            $bankGL = $accounts->get('1113');
            $capitalGL = $accounts->get('3100');

            // Validate account classifications.

            abort_unless(
                $cashGL->account_type === 'asset' &&
                $cashGL->normal_balance === 'debit' &&
                !$cashGL->is_control_account,
                422,
                'Cash in Hand account configuration is invalid.'
            );

            abort_unless(
                $bankGL->account_type === 'asset' &&
                $bankGL->normal_balance === 'debit' &&
                !$bankGL->is_control_account,
                422,
                'Bank Accounts configuration is invalid.'
            );

            abort_unless(
                $capitalGL->account_type === 'equity' &&
                $capitalGL->account_sub_type === 'capital' &&
                $capitalGL->normal_balance === 'credit' &&
                !$capitalGL->is_control_account,
                422,
                'Owner Capital account configuration is invalid.'
            );

            // 10. Generate system journal entry number.

            $year = \Carbon\Carbon::parse(
                $fiscalYear->start_date
            )->format('Y');

            $prefix = "JE-{$year}-";

            $lastSequence = DB::table('journal_entries')
                ->where('company_id', $companyId)
                ->where('entry_number', 'like', $prefix . '%')
                ->selectRaw(
                    "COALESCE(MAX(CAST(SUBSTRING_INDEX(entry_number, '-', -1) AS UNSIGNED)), 0) as max_sequence"
                )
                ->value('max_sequence');

            $entryNumber = $prefix . str_pad(
                ((int) $lastSequence) + 1,
                4,
                '0',
                STR_PAD_LEFT
            );

            // 11. Save original account values for audit.

            $oldCashAccount = $cashAccount->toArray();
            $oldBankAccount = $bankAccount->toArray();

            // 12. Update operational cash and bank balances.

            $cashAccount->update([
                'opening_balance' => $cashAmount,
                'current_balance' => $cashAmount,
            ]);

            $bankAccount->update([
                'opening_balance' => $bankAmount,
                'current_balance' => $bankAmount,
            ]);

            // 13. Create cash opening transaction.

            if ($cashAmount > 0) {
                CashBankTransaction::create([
                    'cash_bank_account_id' => $cashAccount->id,
                    'branch_id' => null,
                    'transaction_date' => $openingDate,
                    'transaction_type' => 'opening_balance',
                    'direction' => 'in',
                    'amount' => $cashAmount,
                    'currency' => $cashAccount->currency,
                    'reference_type' => $cashAccount->getMorphClass(),
                    'reference_id' => $cashAccount->id,
                    'reference_number' => 'OPENING-BALANCE',
                    'description' => 'Initial company cash opening balance.',
                    'balance_after' => $cashAmount,
                    'created_by' => auth()->id(),
                    'posted_at' => now(),
                ]);
            }

            // 14. Create bank opening transaction.

            if ($bankAmount > 0) {
                CashBankTransaction::create([
                    'cash_bank_account_id' => $bankAccount->id,
                    'branch_id' => null,
                    'transaction_date' => $openingDate,
                    'transaction_type' => 'opening_balance',
                    'direction' => 'in',
                    'amount' => $bankAmount,
                    'currency' => $bankAccount->currency,
                    'reference_type' => $bankAccount->getMorphClass(),
                    'reference_id' => $bankAccount->id,
                    'reference_number' => 'OPENING-BALANCE',
                    'description' => 'Initial company bank opening balance.',
                    'balance_after' => $bankAmount,
                    'created_by' => auth()->id(),
                    'posted_at' => now(),
                ]);
            }

            // 15. Create posted accounting journal entry.

            $journalEntry = JournalEntry::create([
                'company_id' => $companyId,
                'branch_id' => null,
                'fiscal_year_id' => $fiscalYear->id,
                'accounting_period_id' => $period->id,
                'entry_number' => $entryNumber,
                'entry_date' => $openingDate,
                'reference_number' => 'OPENING-BALANCE',
                'description' => 'Initial company opening balance.',
                'source_type' => $sourceType,
                'source_id' => $companyId,
                'status' => 'posted',
                'total_debit' => $totalAmount,
                'total_credit' => $totalAmount,
                'created_by' => auth()->id(),
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            // 16. Debit Cash in Hand.

            $lineNumber = 1;

            if ($cashAmount > 0) {
                $journalEntry->lines()->create([
                    'chart_of_account_id' => $cashGL->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Initial company cash balance.',
                    'debit' => $cashAmount,
                    'credit' => 0,
                ]);
            }

            // 17. Debit Bank Accounts.

            if ($bankAmount > 0) {
                $journalEntry->lines()->create([
                    'chart_of_account_id' => $bankGL->id,
                    'line_number' => $lineNumber++,
                    'description' => 'Initial company bank balance.',
                    'debit' => $bankAmount,
                    'credit' => 0,
                ]);
            }

            // 18. Credit Owner Capital.

            $journalEntry->lines()->create([
                'chart_of_account_id' => $capitalGL->id,
                'line_number' => $lineNumber,
                'description' => 'Initial owner capital contribution.',
                'debit' => 0,
                'credit' => $totalAmount,
            ]);

            // 19. Audit cash account update.

            $audit = app(AuditService::class);

            $audit->log(
                $cashAccount,
                'updated',
                $oldCashAccount,
                $cashAccount->fresh()->toArray(),
                'Company opening cash balance initialized.',
                ['journal_entry_id' => $journalEntry->id],
                auth()->user(),
                $companyId,
                null
            );

            // 20. Audit bank account update.

            $audit->log(
                $bankAccount,
                'updated',
                $oldBankAccount,
                $bankAccount->fresh()->toArray(),
                'Company opening bank balance initialized.',
                ['journal_entry_id' => $journalEntry->id],
                auth()->user(),
                $companyId,
                null
            );

            // 21. Audit posted journal entry.

            $audit->log(
                $journalEntry,
                'posted',
                null,
                $journalEntry->load('lines')->toArray(),
                'Company opening balance journal entry created and posted.',
                [
                    'cash_account_id' => $cashAccount->id,
                    'bank_account_id' => $bankAccount->id,
                ],
                auth()->user(),
                $companyId,
                null
            );

            return response()->json([
                'success' => true,
                'message' => 'Company opening balance created and posted successfully.',
                'data' => [
                    'cash_account' => $cashAccount->fresh(),
                    'bank_account' => $bankAccount->fresh(),
                    'journal_entry' => $journalEntry->load('lines'),
                    'total_opening_balance' => $totalAmount,
                ],
            ], 201);
        });
    }


    public function index(Request $request)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $accounts = CashBankAccount::query()
            ->with(['branch', 'chartOfAccount'])
            ->where('company_id', $companyId)
            ->where(function ($query) use ($branchIds) {
                $query->whereNull('branch_id')
                    ->orWhereIn('branch_id', $branchIds);
            })
            ->when($request->filled('branch_id'), function ($query) use ($request, $branchIds) {
                $branchId = $request->branch_id;

                abort_unless(
                    $branchIds->contains($branchId),
                    403,
                    'Unauthorized branch access.'
                );

                $query->where('branch_id', $branchId);
            })
            ->when($request->filled('account_type'), function ($query) use ($request) {
                $query->where('account_type', $request->account_type);
            })
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->boolean('status'));
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->search;

                $query->where(function ($q) use ($search) {
                    $q->where('account_name', 'like', "%{$search}%")
                        ->orWhere('bank_name', 'like', "%{$search}%")
                        ->orWhere('account_number', 'like', "%{$search}%")
                        ->orWhere('account_title', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(15);

        return response()->json($accounts);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid', 'exists:branches,id'],
            'account_name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(['cash', 'bank'])],
            'chart_of_account_id' => [
                'required',
                'uuid',
                'exists:chart_of_accounts,id',
            ],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'account_title' => ['nullable', 'string', 'max:255'],
            'iban' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],
        ]);

        if (
            !empty($validated['branch_id']) &&
            !$branchIds->contains($validated['branch_id'])
        ) {
            abort(403, 'Unauthorized branch access.');
        }

        $expectedAccountCode = $validated['account_type'] === 'cash'
            ? '1112'
            : '1113';

        $chartOfAccount = ChartOfAccount::query()
            ->where('id', $validated['chart_of_account_id'])
            ->where('company_id', $companyId)
            ->where('account_code', $expectedAccountCode)
            ->where('account_type', 'asset')
            ->where('account_subtype', 'current_asset')
            ->where('normal_balance', 'debit')
            ->where('is_control_account', false)
            ->where('status', true)
            ->first();

        if (!$chartOfAccount) {
            return response()->json([
                'message' => "Selected GL account is invalid for this {$validated['account_type']} account.",
            ], 422);
        }

        $account = DB::transaction(function () use (
            $validated,
            $companyId
        ) {
            return CashBankAccount::create([
                'company_id' => $companyId,
                'branch_id' => $validated['branch_id'] ?? null,
                'chart_of_account_id' => $validated['chart_of_account_id'],
                'account_name' => $validated['account_name'],
                'account_type' => $validated['account_type'],
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'account_title' => $validated['account_title'] ?? null,
                'iban' => $validated['iban'] ?? null,
                'currency' => strtoupper($validated['currency']),
                'opening_balance' => 0,
                'current_balance' => 0,
                'is_default' => false,
                'status' => true,
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        return response()->json([
            'message' => 'Cash/Bank account created successfully.',
            'data' => $account->load(['branch', 'chartOfAccount']),
        ], 201);
    }

    public function show(string $accountId)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $account = CashBankAccount::query()
            ->with(['branch', 'chartOfAccount'])
            ->where('company_id', $companyId)
            ->where(function ($query) use ($branchIds) {
                $query->whereNull('branch_id')
                    ->orWhereIn('branch_id', $branchIds);
            })
            ->where('id', $accountId)
            ->firstOrFail();

        return response()->json([
            'data' => $account,
        ]);
    }
}