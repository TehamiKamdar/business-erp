<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\JournalEntryLine;
use Illuminate\Http\Request;

class GeneralLedgerController extends Controller
{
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
        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'chart_of_account_id' => ['required', 'uuid'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $companyId = $this->companyId();

        $account = ChartOfAccount::where('company_id', $companyId)
            ->where('id', $validated['chart_of_account_id'])
            ->firstOrFail();

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);
        }

        $baseQuery = JournalEntryLine::query()
            ->join(
                'journal_entries',
                'journal_entry_lines.journal_entry_id',
                '=',
                'journal_entries.id'
            )
            ->where('journal_entry_lines.chart_of_account_id', $account->id)
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->when(
                !empty($validated['branch_id']),
                fn ($q) => $q->where('journal_entries.branch_id', $validated['branch_id'])
            );

        // Opening balance before selected date
        $openingBalance = 0;

        if (!empty($validated['from_date'])) {
            $openingQuery = clone $baseQuery;

            $openingBalance = $openingQuery
                ->whereDate('journal_entries.entry_date', '<', $validated['from_date'])
                ->selectRaw(
                    $account->normal_balance === 'debit'
                        ? 'COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as balance'
                        : 'COALESCE(SUM(journal_entry_lines.credit - journal_entry_lines.debit), 0) as balance'
                )
                ->value('balance');
        }

        // Transactions within selected date range
        $transactionQuery = clone $baseQuery;

        $transactionQuery
            ->when(
                !empty($validated['from_date']),
                fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $validated['from_date'])
            )
            ->when(
                !empty($validated['to_date']),
                fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $validated['to_date'])
            );

        $transactionQuery
            ->with([
                'journalEntry.branch',
                'journalEntry.fiscalYear',
                'account',
            ])
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.entry_number')
            ->orderBy('journal_entry_lines.line_number')
            ->select('journal_entry_lines.*');

        $lines = $transactionQuery->paginate(25);

        // Calculate balance of all transactions before current page
        $previousBalance = 0;

        if ($lines->currentPage() > 1) {
            $previousQuery = clone $baseQuery;

            $previousQuery
                ->when(
                    !empty($validated['from_date']),
                    fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $validated['from_date'])
                )
                ->when(
                    !empty($validated['to_date']),
                    fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $validated['to_date'])
                );

            $previousTransactions = $previousQuery
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_entries.entry_number')
                ->orderBy('journal_entry_lines.line_number')
                ->limit(($lines->currentPage() - 1) * $lines->perPage())
                ->get([
                    'journal_entry_lines.debit',
                    'journal_entry_lines.credit',
                ]);

            foreach ($previousTransactions as $previousLine) {
                $previousBalance += $account->normal_balance === 'debit'
                    ? (float) $previousLine->debit - (float) $previousLine->credit
                    : (float) $previousLine->credit - (float) $previousLine->debit;
            }
        }

        $runningBalance = (float) $openingBalance + $previousBalance;

        $data = $lines->getCollection()->map(function ($line) use (&$runningBalance, $account) {

            $debit = (float) $line->debit;
            $credit = (float) $line->credit;

            $runningBalance += $account->normal_balance === 'debit'
                ? $debit - $credit
                : $credit - $debit;

            return [
                'date' => $line->journalEntry->entry_date,
                'entry_number' => $line->journalEntry->entry_number,
                'reference_number' => $line->journalEntry->reference_number,
                'description' => $line->description
                    ?? $line->journalEntry->description,
                'debit' => $line->debit,
                'credit' => $line->credit,
                'running_balance' => number_format($runningBalance, 2, '.', ''),
                'branch' => $line->journalEntry->branch?->name,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'account' => $account,
                'opening_balance' => number_format((float) $openingBalance, 2, '.', ''),
                'closing_balance' => number_format($runningBalance, 2, '.', ''),
                'transactions' => $data,
                'pagination' => [
                    'current_page' => $lines->currentPage(),
                    'last_page' => $lines->lastPage(),
                    'per_page' => $lines->perPage(),
                    'total' => $lines->total(),
                ],
            ],
        ]);
    }
}
