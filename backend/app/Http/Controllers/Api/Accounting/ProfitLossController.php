<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\JournalEntryLine;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ProfitLossController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'fiscal_year_id' => ['nullable', 'uuid'],
            'accounting_period_id' => ['nullable', 'uuid'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $companyId = $this->companyId();

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);
        }

        $accounts = ChartOfAccount::query()
            ->where('company_id', $companyId)
            ->where('status', true)
            ->whereIn('account_type', ['income', 'expense'])
            ->orderBy('account_code')
            ->get();

        $query = JournalEntryLine::query()
            ->join(
                'journal_entries',
                'journal_entries.id',
                '=',
                'journal_entry_lines.journal_entry_id'
            )
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereIn(
                'journal_entry_lines.chart_of_account_id',
                $accounts->pluck('id')
            )
            ->when(
                !empty($validated['branch_id']),
                fn ($q) => $q->where(
                    'journal_entries.branch_id',
                    $validated['branch_id']
                )
            )
            ->when(
                !empty($validated['fiscal_year_id']),
                fn ($q) => $q->where(
                    'journal_entries.fiscal_year_id',
                    $validated['fiscal_year_id']
                )
            )
            ->when(
                !empty($validated['accounting_period_id']),
                fn ($q) => $q->where(
                    'journal_entries.accounting_period_id',
                    $validated['accounting_period_id']
                )
            )
            ->when(
                !empty($validated['from_date']),
                fn ($q) => $q->whereDate(
                    'journal_entries.entry_date',
                    '>=',
                    $validated['from_date']
                )
            )
            ->when(
                !empty($validated['to_date']),
                fn ($q) => $q->whereDate(
                    'journal_entries.entry_date',
                    '<=',
                    $validated['to_date']
                )
            );

        $balances = $query
            ->selectRaw('
                journal_entry_lines.chart_of_account_id,
                SUM(journal_entry_lines.debit) as debit,
                SUM(journal_entry_lines.credit) as credit
            ')
            ->groupBy('journal_entry_lines.chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');

        $income = $this->formatAccounts(
            $accounts->where('account_type', 'income'),
            $balances,
            'credit'
        );

        $expenses = $this->formatAccounts(
            $accounts->where('account_type', 'expense'),
            $balances,
            'debit'
        );

        $totalIncome = $income->sum('amount');
        $totalExpenses = $expenses->sum('amount');

        return response()->json([
            'success' => true,
            'data' => [
                'filters' => $validated,
                'income' => $income->values(),
                'expenses' => $expenses->values(),
                'total_income' => $this->money($totalIncome),
                'total_expenses' => $this->money($totalExpenses),
                'net_profit' => $this->money(
                    $totalIncome - $totalExpenses
                ),
                'is_profitable' => $totalIncome >= $totalExpenses,
            ],
        ]);
    }
    
    /**
     * @param Collection<int, ChartOfAccount> $accounts
     * @param Collection<string, object> $balances
     * @return Collection<int, array>
     */
    private function formatAccounts(
        Collection $accounts,
        Collection $balances,
        string $normalBalance
    ): Collection {
        return $accounts
            ->map(function ($account) use ($balances, $normalBalance) {
                $balance = $balances->get($account->id);

                $debit = (float) ($balance->debit ?? 0);
                $credit = (float) ($balance->credit ?? 0);

                $amount = $normalBalance === 'credit'
                    ? $credit - $debit
                    : $debit - $credit;

                return [
                    'account_id' => $account->id,
                    'account_code' => $account->account_code,
                    'account_name' => $account->name,
                    'account_type' => $account->account_type,
                    'amount' => $this->money($amount),
                ];
            })
            ->filter(fn ($row) => (float) $row['amount'] != 0)
            ->values();
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique()
            ->values();

        abort_if(
            $companyIds->count() !== 1,
            403,
            'Company context not found.'
        );

        return $companyIds->first();
    }

    private function authorizeBranch(string $branchId): void
    {
        $hasAccess = auth()->user()
            ->branches()
            ->where('branches.id', $branchId)
            ->exists();

        abort_unless(
            $hasAccess,
            403,
            'You do not have access to this branch.'
        );
    }
}
