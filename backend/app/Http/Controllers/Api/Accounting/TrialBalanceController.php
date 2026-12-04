<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class TrialBalanceController extends Controller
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

        $this->authorizeFilters($validated);

        $fiscalYear = $this->getFiscalYear($validated, $companyId);
        $period = $this->getAccountingPeriod($validated, $companyId);

        $accounts = ChartOfAccount::where('company_id', $companyId)
            ->where('status', true)
            ->orderBy('account_code')
            ->get();

        $baseQuery = $this->baseLedgerQuery($companyId, $validated);

        $openingBalances = $this->getOpeningBalances(
            clone $baseQuery,
            $validated,
            $fiscalYear,
            $period
        );

        $periodBalances = $this->getPeriodBalances(
            clone $baseQuery,
            $validated,
            $fiscalYear,
            $period
        );

        $data = $this->formatAccounts(
            $accounts,
            $openingBalances,
            $periodBalances
        );

        $totals = $this->calculateTotals($data);

        return response()->json([
            'success' => true,
            'data' => [
                'filters' => $validated,
                'accounts' => $data,
                'totals' => $totals,
            ],
        ]);
    }

    private function authorizeFilters(array $validated): void
    {
        if (!empty($validated['branch_id'])) {
            $hasAccess = auth()->user()
                ->branches()
                ->where('branches.id', $validated['branch_id'])
                ->exists();

            abort_unless($hasAccess, 403, 'You do not have access to this branch.');
        }
    }

    private function getFiscalYear(array $validated, string $companyId): ?FiscalYear
    {
        if (empty($validated['fiscal_year_id'])) {
            return null;
        }

        return FiscalYear::where('company_id', $companyId)
            ->findOrFail($validated['fiscal_year_id']);
    }

    private function getAccountingPeriod(
        array $validated,
        string $companyId
    ): ?AccountingPeriod {
        if (empty($validated['accounting_period_id'])) {
            return null;
        }

        return AccountingPeriod::whereHas(
            'fiscalYear',
            fn($q) => $q->where('company_id', $companyId)
        )->findOrFail($validated['accounting_period_id']);
    }

    private function baseLedgerQuery(string $companyId, array $validated)
    {
        return JournalEntryLine::query()
            ->join(
                'journal_entries',
                'journal_entry_lines.journal_entry_id',
                '=',
                'journal_entries.id'
            )
            ->join(
                'chart_of_accounts',
                'journal_entry_lines.chart_of_account_id',
                '=',
                'chart_of_accounts.id'
            )
            ->where('journal_entries.company_id', $companyId)
            ->where('journal_entries.status', 'posted')
            ->where('chart_of_accounts.company_id', $companyId)
            ->when(
                !empty($validated['branch_id']),
                fn($q) => $q->where(
                    'journal_entries.branch_id',
                    $validated['branch_id']
                )
            );
    }

    private function getOpeningBalances(
        $query,
        array $validated,
        ?FiscalYear $fiscalYear,
        ?AccountingPeriod $period
    ): Collection {
        $fromDate = $validated['from_date']
            ?? ($period ? (string) $period->start_date : null)
            ?? ($fiscalYear ? (string) $fiscalYear->start_date : null);

        if (!$fromDate) {
            return collect();
        }

        return $query
            ->whereDate('journal_entries.entry_date', '<', $fromDate)
            ->selectRaw('
            journal_entry_lines.chart_of_account_id,
            SUM(journal_entry_lines.debit) as debit,
            SUM(journal_entry_lines.credit) as credit
        ')
            ->groupBy('journal_entry_lines.chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');
    }

    private function getPeriodBalances(
        $query,
        array $validated,
        ?FiscalYear $fiscalYear,
        ?AccountingPeriod $period
    ): Collection {
        $query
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
        if (!empty($validated['from_date'])) {
            $query->whereDate(
                'journal_entries.entry_date',
                '>=',
                $validated['from_date']
            );
        } elseif ($fiscalYear) {
            $query->whereDate(
                'journal_entries.entry_date',
                '>=',
                $fiscalYear->start_date
            );
        }

        if (!empty($validated['to_date'])) {
            $query->whereDate(
                'journal_entries.entry_date',
                '<=',
                $validated['to_date']
            );
        } elseif ($period) {
            $query->whereDate(
                'journal_entries.entry_date',
                '<=',
                $period->end_date
            );
        } elseif ($fiscalYear) {
            $query->whereDate(
                'journal_entries.entry_date',
                '<=',
                $fiscalYear->end_date
            );
        }

        return $query
            ->selectRaw('
                journal_entry_lines.chart_of_account_id,
                SUM(journal_entry_lines.debit) as debit,
                SUM(journal_entry_lines.credit) as credit
            ')
            ->groupBy('journal_entry_lines.chart_of_account_id')
            ->get()
            ->keyBy('chart_of_account_id');
    }


    private function formatAccounts(
        Collection $accounts,
        Collection $openingBalances,
        Collection $periodBalances
    ): Collection {
        return $accounts
            ->map(function ($account) use ($openingBalances, $periodBalances) {
                $opening = $openingBalances->get($account->id);
                $period = $periodBalances->get($account->id);

                $openingDebit = (float) ($opening->debit ?? 0);
                $openingCredit = (float) ($opening->credit ?? 0);

                $periodDebit = (float) ($period->debit ?? 0);
                $periodCredit = (float) ($period->credit ?? 0);

                $isDebit = $account->normal_balance === 'debit';

                $netOpening = $isDebit
                    ? $openingDebit - $openingCredit
                    : $openingCredit - $openingDebit;

                $netClosing = $isDebit
                    ? ($openingDebit + $periodDebit) - ($openingCredit + $periodCredit)
                    : ($openingCredit + $periodCredit) - ($openingDebit + $periodDebit);

                $openingDebitBalance = $isDebit
                    ? max($netOpening, 0)
                    : max(-$netOpening, 0);

                $openingCreditBalance = $isDebit
                    ? max(-$netOpening, 0)
                    : max($netOpening, 0);

                $closingDebitBalance = $isDebit
                    ? max($netClosing, 0)
                    : max(-$netClosing, 0);

                $closingCreditBalance = $isDebit
                    ? max(-$netClosing, 0)
                    : max($netClosing, 0);

                return [
                    'account_id' => $account->id,
                    'account_code' => $account->account_code,
                    'account_name' => $account->name,
                    'account_type' => $account->account_type,
                    'normal_balance' => $account->normal_balance,

                    'opening_debit' => $this->money($openingDebitBalance),
                    'opening_credit' => $this->money($openingCreditBalance),

                    'period_debit' => $this->money($periodDebit),
                    'period_credit' => $this->money($periodCredit),

                    'closing_debit' => $this->money($closingDebitBalance),
                    'closing_credit' => $this->money($closingCreditBalance),
                ];
            })
            ->filter(function ($row) {
                return
                    (float) $row['opening_debit'] != 0 ||
                    (float) $row['opening_credit'] != 0 ||
                    (float) $row['period_debit'] != 0 ||
                    (float) $row['period_credit'] != 0;
            })
            ->values();
    }
    

    private function calculateTotals(Collection $data): array
    {
        $fields = [
            'opening_debit',
            'opening_credit',
            'period_debit',
            'period_credit',
            'closing_debit',
            'closing_credit',
        ];

        $totals = [];

        foreach ($fields as $field) {
            $totals[$field] = (float) $data->sum(
                fn($row) => (float) $row[$field]
            );

            $totals[$field] = $this->money($totals[$field]);
        }

        $totals['is_balanced'] = abs(
            (float) $totals['closing_debit']
            - (float) $totals['closing_credit']
        ) < 0.01;

        return $totals;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
