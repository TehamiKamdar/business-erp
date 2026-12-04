<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\FiscalYear;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JournalEntryController extends Controller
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

    private function authorizeBranch(string $branchId): void
    {
        $hasAccess = auth()->user()
            ->branches()
            ->where('branches.id', $branchId)
            ->exists();

        abort_unless($hasAccess, 403, 'You do not have access to this branch.');
    }

    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $filters = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'fiscal_year_id' => ['nullable', 'uuid'],
            'accounting_period_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:draft,posted,reversed'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $entries = JournalEntry::query()
            ->where('company_id', $companyId)
            ->with([
                'branch:id,name',
                'fiscalYear:id,name',
                'accountingPeriod:id,name',
                'creator:id,name',
                'poster:id,name',
            ])
            ->withCount('lines')
            ->when(
                $filters['branch_id'] ?? null,
                fn ($query, $value) => $query->where('branch_id', $value)
            )
            ->when(
                $filters['fiscal_year_id'] ?? null,
                fn ($query, $value) => $query->where('fiscal_year_id', $value)
            )
            ->when(
                $filters['accounting_period_id'] ?? null,
                fn ($query, $value) => $query->where('accounting_period_id', $value)
            )
            ->when(
                $filters['status'] ?? null,
                fn ($query, $value) => $query->where('status', $value)
            )
            ->when(
                $filters['from_date'] ?? null,
                fn ($query, $value) => $query->whereDate('entry_date', '>=', $value)
            )
            ->when(
                $filters['to_date'] ?? null,
                fn ($query, $value) => $query->whereDate('entry_date', '<=', $value)
            )
            ->when(
                $filters['search'] ?? null,
                function ($query, $value) {
                    $query->where(function ($q) use ($value) {
                        $q->where('entry_number', 'like', "%{$value}%")
                            ->orWhere('reference_number', 'like', "%{$value}%")
                            ->orWhere('description', 'like', "%{$value}%");
                    });
                }
            )
            ->latest('entry_date')
            ->latest('created_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $entries,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid', 'exists:branches,id'],
            'fiscal_year_id' => ['required', 'uuid', 'exists:fiscal_years,id'],
            'accounting_period_id' => ['required', 'uuid', 'exists:accounting_periods,id'],

            'entry_number' => [
                'required',
                'string',
                'max:255',
                \Illuminate\Validation\Rule::unique('journal_entries', 'entry_number')
                    ->where('company_id', $companyId),
            ],

            'entry_date' => ['required', 'date'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],

            'lines' => ['required', 'array', 'min:2'],
            'lines.*.chart_of_account_id' => ['required', 'uuid', 'distinct', 'exists:chart_of_accounts,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.debit' => ['required', 'numeric', 'min:0'],
            'lines.*.credit' => ['required', 'numeric', 'min:0'],
        ]);

        $fiscalYear = FiscalYear::where('id', $validated['fiscal_year_id'])
            ->where('company_id', $companyId)
            ->where('status', 'open')
            ->firstOrFail();

        $period = AccountingPeriod::where('id', $validated['accounting_period_id'])
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'open')
            ->firstOrFail();

        $entryDate = \Carbon\Carbon::parse($validated['entry_date']);

        abort_if(
            $entryDate->lt($fiscalYear->start_date) ||
            $entryDate->gt($fiscalYear->end_date) ||
            $entryDate->lt($period->start_date) ||
            $entryDate->gt($period->end_date),
            422,
            'Entry date must be within the selected fiscal year and accounting period.'
        );

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);

            abort_unless(
                \App\Models\Branch::where('id', $validated['branch_id'])
                    ->where('company_id', $companyId)
                    ->exists(),
                422,
                'Selected branch does not belong to this company.'
            );
        }

        $accountIds = collect($validated['lines'])
            ->pluck('chart_of_account_id')
            ->unique();

        $accounts = ChartOfAccount::where('company_id', $companyId)
            ->whereIn('id', $accountIds)
            ->where('status', true)
            ->where('allow_manual_entries', true)
            ->where('is_control_account', false)
            ->get()
            ->keyBy('id');

        abort_if(
            $accounts->count() !== $accountIds->count(),
            422,
            'One or more accounts are invalid, inactive, or do not allow manual entries.'
        );

        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($validated['lines'] as $line) {
            $debit = round((float) $line['debit'], 2);
            $credit = round((float) $line['credit'], 2);

            abort_if(
                ($debit > 0 && $credit > 0) || ($debit == 0 && $credit == 0),
                422,
                'Each journal line must contain either debit or credit, not both.'
            );

            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        $totalDebit = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);

        abort_if(
            $totalDebit <= 0 || $totalDebit !== $totalCredit,
            422,
            'Journal entry debit and credit totals must be equal and greater than zero.'
        );

        $journalEntry = DB::transaction(function () use (
            $validated,
            $companyId,
            $totalDebit,
            $totalCredit
        ) {
            $entry = JournalEntry::create([
                'company_id' => $companyId,
                'branch_id' => $validated['branch_id'] ?? null,
                'fiscal_year_id' => $validated['fiscal_year_id'],
                'accounting_period_id' => $validated['accounting_period_id'],
                'entry_number' => $validated['entry_number'],
                'entry_date' => $validated['entry_date'],
                'reference_number' => $validated['reference_number'] ?? null,
                'description' => $validated['description'] ?? null,
                'status' => 'draft',
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'created_by' => auth()->id(),
            ]);

            foreach ($validated['lines'] as $index => $line) {
                $entry->lines()->create([
                    'chart_of_account_id' => $line['chart_of_account_id'],
                    'line_number' => $index + 1,
                    'description' => $line['description'] ?? null,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                ]);
            }
            $this->auditService->log(
                $entry,
                'created',
                null,
                $entry->load('lines')->toArray(),
                'Journal entry created'
            );

            return $entry;
        });

        return response()->json([
            'success' => true,
            'message' => 'Journal entry created successfully.',
            'data' => $journalEntry->load([
                'lines.account',
                'fiscalYear',
                'accountingPeriod',
                'creator',
            ]),
        ], 201);
    }

    public function post(string $id)
    {
        $entry = JournalEntry::where('company_id', $this->companyId())
            ->with(['lines', 'fiscalYear', 'accountingPeriod'])
            ->findOrFail($id);

        if ($entry->status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only draft journal entries can be posted.',
            ], 422);
        }

        if ($entry->fiscalYear->status !== 'open') {
            return response()->json([
                'success' => false,
                'message' => 'Fiscal year is not open.',
            ], 422);
        }

        if ($entry->accountingPeriod->status !== 'open') {
            return response()->json([
                'success' => false,
                'message' => 'Accounting period is not open.',
            ], 422);
        }

        if (
            $entry->total_debit <= 0 ||
            bccomp((string) $entry->total_debit, (string) $entry->total_credit, 2) !== 0
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Journal entry is not balanced.',
            ], 422);
        }

        return DB::transaction(function () use ($entry) {

            $entry = JournalEntry::whereKey($entry->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($entry->status !== 'draft') {
                return response()->json([
                    'success' => false,
                    'message' => 'Journal entry has already been processed.',
                ], 422);
            }

            $oldValues = $entry->getOriginal();

            $entry->update([
                'status' => 'posted',
                'posted_by' => auth()->id(),
                'posted_at' => now(),
            ]);

            $this->auditService->log(
                $entry,
                'posted',
                $oldValues,
                $entry->fresh()->load('lines')->toArray(),
                'Journal entry posted'
            );

            return response()->json([
                'success' => true,
                'message' => 'Journal entry posted successfully.',
                'data' => $entry->fresh()->load([
                    'lines.account',
                    'fiscalYear',
                    'accountingPeriod',
                    'creator',
                    'poster',
                ]),
            ]);
        });
    }
}