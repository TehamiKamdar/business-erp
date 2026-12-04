<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\JournalEntryLine;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class BalanceSheetController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'fiscal_year_id' => ['nullable', 'uuid'],
            'accounting_period_id' => ['nullable', 'uuid'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $companyId = $this->companyId();

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);
        }

        $asOfDate = $validated['as_of_date'] ?? now()->toDateString();

        $accounts = ChartOfAccount::query()
            ->where('company_id', $companyId)
            ->where('status', true)
            ->whereIn('account_type', [
                'asset',
                'liability',
                'equity',
            ])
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
            ->whereDate('journal_entries.entry_date', '<=', $asOfDate)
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

        $assets = $this->formatAccounts(
            $accounts->where('account_type', 'asset'),
            $balances
        );

        $liabilities = $this->formatAccounts(
            $accounts->where('account_type', 'liability'),
            $balances
        );

        $equity = $this->formatAccounts(
            $accounts->where('account_type', 'equity'),
            $balances
        );

        $totalAssets = $assets->sum('amount');
        $totalLiabilities = $liabilities->sum('amount');
        $totalEquity = $equity->sum('amount');

        // Current year profit/loss from income and expense accounts.
        $profitLossQuery = JournalEntryLine::query()
            ->join(
                'journal_entries',
                'journal_entries.id',
                '=',
                'journal_entry_lines.journal_entry_id'
            )
            ->join(
                'chart_of_accounts',
                'chart_of_accounts.id',
                '=',
                'journal_entry_lines.chart_of_account_id'
            )
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->whereDate('journal_entries.entry_date', '<=', $asOfDate)
            ->whereIn('chart_of_accounts.account_type', [
                'income',
                'expense',
            ])
            ->where('chart_of_accounts.company_id', $companyId)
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
            );

        $profitLoss = $profitLossQuery
            ->selectRaw('
                SUM(
                    CASE
                        WHEN chart_of_accounts.account_type = "income"
                        THEN journal_entry_lines.credit - journal_entry_lines.debit
                        ELSE 0
                    END
                ) as total_income,
                SUM(
                    CASE
                        WHEN chart_of_accounts.account_type = "expense"
                        THEN journal_entry_lines.debit - journal_entry_lines.credit
                        ELSE 0
                    END
                ) as total_expenses
            ')
            ->first();

        $currentProfit = (float) ($profitLoss->total_income ?? 0)
            - (float) ($profitLoss->total_expenses ?? 0);

        $totalEquityWithProfit = $totalEquity + $currentProfit;

        $totalLiabilitiesAndEquity =
            $totalLiabilities + $totalEquityWithProfit;

        return response()->json([
            'success' => true,
            'data' => [
                'as_of_date' => $asOfDate,
                'filters' => $validated,
                'assets' => $assets->values(),
                'liabilities' => $liabilities->values(),
                'equity' => $equity->values(),
                'current_year_profit' => $this->money($currentProfit),
                'total_assets' => $this->money($totalAssets),
                'total_liabilities' => $this->money($totalLiabilities),
                'total_equity' => $this->money($totalEquityWithProfit),
                'total_liabilities_and_equity' =>
                    $this->money($totalLiabilitiesAndEquity),
                'difference' => $this->money(
                    $totalAssets - $totalLiabilitiesAndEquity
                ),
                'is_balanced' => abs(
                    $totalAssets - $totalLiabilitiesAndEquity
                ) < 0.01,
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
        Collection $balances
    ): Collection {
        return $accounts
            ->map(function ($account) use ($balances) {
                $balance = $balances->get($account->id);

                $debit = (float) ($balance->debit ?? 0);
                $credit = (float) ($balance->credit ?? 0);

                $amount = $account->normal_balance === 'debit'
                    ? $debit - $credit
                    : $credit - $debit;

                return [
                    'account_id' => $account->id,
                    'account_code' => $account->account_code,
                    'account_name' => $account->name,
                    'account_type' => $account->account_type,
                    'normal_balance' => $account->normal_balance,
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
