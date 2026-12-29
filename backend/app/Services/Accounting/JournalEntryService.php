<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JournalEntryService
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    /**
     * Create a manual journal entry in draft status.
     */
    public function createDraft(
        array $data,
        string $companyId,
        ?EloquentModel $actor = null
    ): JournalEntry {
        return DB::transaction(function () use (
            $data,
            $companyId,
            $actor
        ) {
            $data['entry_number'] = $data['entry_number']
                ?? $this->generateEntryNumber(
                    $companyId,
                    $data['entry_date'],
                    $data['fiscal_year_id']
                );

            return $this->createEntry(
                data: $data,
                companyId: $companyId,
                isManual: true,
                shouldPost: false,
                actor: $actor
            );
        });
    }

    /**
     * Update an existing draft journal entry.
     */
    public function updateDraft(
        JournalEntry|string $journalEntry,
        array $data,
        string $companyId,
        ?EloquentModel $actor = null
    ): JournalEntry {
        return DB::transaction(function () use (
            $journalEntry,
            $data,
            $companyId,
            $actor
        ) {
            $entryId = $journalEntry instanceof JournalEntry
                ? $journalEntry->getKey()
                : $journalEntry;

            $entry = JournalEntry::where('company_id', $companyId)
                ->whereKey($entryId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($entry->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft journal entries can be updated.',
                ]);
            }

            // Ensure entry number is unique within the company.
            $numberExists = JournalEntry::where('company_id', $companyId)
                ->where('entry_number', $data['entry_number'])
                ->whereKeyNot($entry->getKey())
                ->exists();

            if ($numberExists) {
                throw ValidationException::withMessages([
                    'entry_number' => 'This journal entry number is already in use.',
                ]);
            }

            // Lock and validate fiscal year.
            $fiscalYear = FiscalYear::whereKey($data['fiscal_year_id'])
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if (!$fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'Selected fiscal year is invalid or closed.',
                ]);
            }

            // Lock and validate accounting period.
            $period = AccountingPeriod::whereKey(
                $data['accounting_period_id']
            )
                ->where('fiscal_year_id', $fiscalYear->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if (!$period) {
                throw ValidationException::withMessages([
                    'accounting_period_id' => 'Selected accounting period is invalid or closed.',
                ]);
            }

            $entryDate = Carbon::parse($data['entry_date']);

            if (
                $entryDate->lt($fiscalYear->start_date) ||
                $entryDate->gt($fiscalYear->end_date) ||
                $entryDate->lt($period->start_date) ||
                $entryDate->gt($period->end_date)
            ) {
                throw ValidationException::withMessages([
                    'entry_date' => 'Entry date must be within the selected fiscal year and accounting period.',
                ]);
            }

            // Validate branch ownership.
            if (!empty($data['branch_id'])) {
                $branchExists = Branch::whereKey($data['branch_id'])
                    ->where('company_id', $companyId)
                    ->exists();

                if (!$branchExists) {
                    throw ValidationException::withMessages([
                        'branch_id' => 'Selected branch does not belong to this company.',
                    ]);
                }
            }

            $totals = $this->validateBalance($data['lines']);

            // Manual entries cannot use restricted/control accounts.
            $this->validateAccounts(
                $data['lines'],
                $companyId,
                true
            );

            // Capture old entry and lines for audit.
            $oldValues = $entry->load('lines')->toArray();

            $entry->update([
                'branch_id' => $data['branch_id'] ?? null,
                'fiscal_year_id' => $fiscalYear->id,
                'accounting_period_id' => $period->id,
                'entry_number' => $data['entry_number'],
                'entry_date' => $entryDate->toDateString(),
                'reference_number' => $data['reference_number'] ?? null,
                'description' => $data['description'] ?? null,
                'total_debit' => $totals['total_debit'],
                'total_credit' => $totals['total_credit'],
            ]);

            // Replace existing draft lines.
            $entry->lines()->delete();

            foreach ($data['lines'] as $index => $line) {
                $entry->lines()->create([
                    'chart_of_account_id' => $line['chart_of_account_id'],
                    'line_number' => $index + 1,
                    'description' => $line['description'] ?? null,
                    'debit' => number_format(
                        (float) $line['debit'],
                        2,
                        '.',
                        ''
                    ),
                    'credit' => number_format(
                        (float) $line['credit'],
                        2,
                        '.',
                        ''
                    ),
                ]);
            }

            $entry->refresh()->load('lines');

            $this->auditService->log(
                $entry,
                'updated',
                $oldValues,
                $entry->toArray(),
                'Draft journal entry updated.',
                [],
                $actor ?? Auth::user(),
                $companyId,
                $entry->branch_id
            );

            return $entry->load([
                'lines.account',
                'branch',
                'fiscalYear',
                'accountingPeriod',
                'creator',
                'poster',
            ]);
        });
    }
    
    /**
     * Create and immediately post a system-generated journal entry.
     */
    public function createAndPost(
        array $data,
        string $companyId,
        EloquentModel $source,
        ?EloquentModel $actor = null,
        array $metadata = [],
        ?string $entryDate = null
    ): JournalEntry {

        return DB::transaction(function () use (
            $data,
            $companyId,
            $source,
            $actor,
            $metadata,
            $entryDate
        ) {

            // Prevent duplicate journal entries for the same source.
            $existing = $this->findBySource($source, $companyId);

            if ($existing) {
                throw ValidationException::withMessages([
                    'source' => 'A journal entry already exists for this source document.',
                ]);
            }

            // Resolve entry date.
            // Use supplied date or current date when null.
            $resolvedEntryDate = Carbon::parse(
                $entryDate ?? now()
            )->toDateString();

            // Find and lock the open fiscal year for this date.
            $fiscalYear = FiscalYear::where('company_id', $companyId)
                ->where('status', 'open')
                ->where('start_date', '<=', $resolvedEntryDate)
                ->where('end_date', '>=', $resolvedEntryDate)
                ->lockForUpdate()
                ->first();

            if (!$fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'No open fiscal year found for the journal entry date.',
                ]);
            }

            // Find and lock the open accounting period for this date.
            $period = AccountingPeriod::where('fiscal_year_id', $fiscalYear->id)
                ->where('status', 'open')
                ->where('start_date', '<=', $resolvedEntryDate)
                ->where('end_date', '>=', $resolvedEntryDate)
                ->lockForUpdate()
                ->first();

            if (!$period) {
                throw ValidationException::withMessages([
                    'accounting_period_id' => 'No open accounting period found for the journal entry date.',
                ]);
            }

            // Automatically assign accounting dates and IDs.
            $data['entry_date'] = $resolvedEntryDate;
            $data['fiscal_year_id'] = $fiscalYear->id;
            $data['accounting_period_id'] = $period->id;

            // Generate entry number using resolved fiscal year and date.
            $data['entry_number'] = $data['entry_number']
                ?? $this->generateEntryNumber(
                    $companyId,
                    $resolvedEntryDate,
                    $fiscalYear->id
                );

            // Assign source document.
            $data['source_type'] = $source->getMorphClass();
            $data['source_id'] = $source->getKey();

            // Create and post journal entry.
            return $this->createEntry(
                data: $data,
                companyId: $companyId,
                isManual: false,
                shouldPost: true,
                actor: $actor,
                metadata: $metadata
            );
        });
    }

    /**
     * Post an existing draft journal entry.
     */
    public function post(
        JournalEntry|string $journalEntry,
        string $companyId,
        ?EloquentModel $actor = null
    ): JournalEntry {
        return DB::transaction(function () use (
            $journalEntry,
            $companyId,
            $actor
        ) {
            $entryId = $journalEntry instanceof JournalEntry
                ? $journalEntry->getKey()
                : $journalEntry;

            $entry = JournalEntry::where('company_id', $companyId)
                ->whereKey($entryId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($entry->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Only draft journal entries can be posted.',
                ]);
            }

            $fiscalYear = FiscalYear::whereKey($entry->fiscal_year_id)
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if (!$fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'Fiscal year is not open.',
                ]);
            }

            $period = AccountingPeriod::whereKey(
                $entry->accounting_period_id
            )
                ->where('fiscal_year_id', $fiscalYear->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if (!$period) {
                throw ValidationException::withMessages([
                    'accounting_period_id' => 'Accounting period is not open.',
                ]);
            }

            $entryDate = Carbon::parse($entry->entry_date);

            if (
                $entryDate->lt($fiscalYear->start_date) ||
                $entryDate->gt($fiscalYear->end_date) ||
                $entryDate->lt($period->start_date) ||
                $entryDate->gt($period->end_date)
            ) {
                throw ValidationException::withMessages([
                    'entry_date' => 'Entry date is outside the selected fiscal year or accounting period.',
                ]);
            }

            $entry->load('lines');

            $totals = $this->validateBalance(
                $entry->lines->toArray()
            );

            // Also verify stored totals against actual lines.
            if (
                bccomp(
                    (string) $entry->total_debit,
                    $totals['total_debit'],
                    2
                ) !== 0 ||
                bccomp(
                    (string) $entry->total_credit,
                    $totals['total_credit'],
                    2
                ) !== 0
            ) {
                throw ValidationException::withMessages([
                    'lines' => 'Journal entry totals do not match its journal lines.',
                ]);
            }

            $oldValues = $entry->toArray();

            $entry->update([
                'status' => 'posted',
                'posted_by' => ($actor ?? Auth::user())?->getKey(),
                'posted_at' => now(),
            ]);

            $entry->refresh()->load('lines');

            $this->auditService->log(
                $entry,
                'posted',
                $oldValues,
                $entry->toArray(),
                'Journal entry posted.',
                [],
                $actor
            );

            return $entry->load([
                'lines.account',
                'branch',
                'fiscalYear',
                'accountingPeriod',
                'creator',
                'poster',
            ]);
        });
    }

    /**
     * Find a journal entry using its source document.
     */
    public function findBySource(
        EloquentModel $source,
        string $companyId
    ): ?JournalEntry {
        return JournalEntry::where('company_id', $companyId)
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->with('lines')
            ->first();
    }

    /**
     * Generate an automatic journal entry number.
     *
     * The calling transaction must lock the fiscal year first.
     */
    public function generateEntryNumber(
        string $companyId,
        string $entryDate,
        string $fiscalYearId
    ): string {
        $year = Carbon::parse($entryDate)->format('Y');

        $prefix = "JE-{$year}-";

        $lastEntry = JournalEntry::where('company_id', $companyId)
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('entry_number', 'like', $prefix . '%')
            ->orderByDesc('entry_number')
            ->value('entry_number');

        $sequence = 1;

        if (
            $lastEntry &&
            preg_match('/^JE-\d{4}-(\d+)$/', $lastEntry, $matches)
        ) {
            $sequence = ((int) $matches[1]) + 1;
        }

        do {
            $entryNumber = $prefix . str_pad(
                (string) $sequence,
                4,
                '0',
                STR_PAD_LEFT
            );

            $exists = JournalEntry::where('company_id', $companyId)
                ->where('entry_number', $entryNumber)
                ->exists();

            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $entryNumber;
    }

    /**
     * Validate journal line debit and credit amounts.
     */
    public function validateBalance(array $lines): array
    {
        if (count($lines) < 2) {
            throw ValidationException::withMessages([
                'lines' => 'A journal entry must contain at least two lines.',
            ]);
        }

        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($lines as $index => $line) {
            if (
                !isset($line['debit'], $line['credit']) ||
                !is_numeric($line['debit']) ||
                !is_numeric($line['credit'])
            ) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => 'Debit and credit amounts must be numeric.',
                ]);
            }

            $debit = number_format(
                (float) $line['debit'],
                2,
                '.',
                ''
            );

            $credit = number_format(
                (float) $line['credit'],
                2,
                '.',
                ''
            );

            if (
                bccomp($debit, '0.00', 2) < 0 ||
                bccomp($credit, '0.00', 2) < 0
            ) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => 'Debit and credit cannot be negative.',
                ]);
            }

            if (
                (bccomp($debit, '0.00', 2) > 0 &&
                    bccomp($credit, '0.00', 2) > 0) ||
                (bccomp($debit, '0.00', 2) === 0 &&
                    bccomp($credit, '0.00', 2) === 0)
            ) {
                throw ValidationException::withMessages([
                    "lines.{$index}" => 'Each journal line must contain either debit or credit, not both.',
                ]);
            }

            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalCredit = bcadd($totalCredit, $credit, 2);
        }

        if (
            bccomp($totalDebit, '0.00', 2) <= 0 ||
            bccomp($totalDebit, $totalCredit, 2) !== 0
        ) {
            throw ValidationException::withMessages([
                'lines' => 'Journal entry debit and credit totals must be equal and greater than zero.',
            ]);
        }

        return [
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
        ];
    }

    /**
     * Create a journal entry and its lines.
     */
    protected function createEntry(
        array $data,
        string $companyId,
        bool $isManual,
        bool $shouldPost,
        ?EloquentModel $actor = null,
        array $metadata = []
    ): JournalEntry {
        $actor = $actor ?? Auth::user();

        $fiscalYear = FiscalYear::whereKey($data['fiscal_year_id'])
            ->where('company_id', $companyId)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if (!$fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year_id' => 'Selected fiscal year is invalid or closed.',
            ]);
        }

        $period = AccountingPeriod::whereKey(
            $data['accounting_period_id']
        )
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();

        if (!$period) {
            throw ValidationException::withMessages([
                'accounting_period_id' => 'Selected accounting period is invalid or closed.',
            ]);
        }

        $entryDate = Carbon::parse($data['entry_date']);

        if (
            $entryDate->lt($fiscalYear->start_date) ||
            $entryDate->gt($fiscalYear->end_date) ||
            $entryDate->lt($period->start_date) ||
            $entryDate->gt($period->end_date)
        ) {
            throw ValidationException::withMessages([
                'entry_date' => 'Entry date must be within the selected fiscal year and accounting period.',
            ]);
        }

        if (!empty($data['branch_id'])) {
            $branchExists = Branch::whereKey($data['branch_id'])
                ->where('company_id', $companyId)
                ->exists();

            if (!$branchExists) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Selected branch does not belong to this company.',
                ]);
            }
        }

        $totals = $this->validateBalance($data['lines']);

        $this->validateAccounts(
            $data['lines'],
            $companyId,
            $isManual
        );

        $entry = JournalEntry::create([
            'company_id' => $companyId,
            'branch_id' => $data['branch_id'] ?? null,
            'fiscal_year_id' => $fiscalYear->id,
            'accounting_period_id' => $period->id,
            'entry_number' => $data['entry_number'],
            'entry_date' => $entryDate->toDateString(),
            'reference_number' => $data['reference_number'] ?? null,
            'description' => $data['description'] ?? null,
            'source_type' => $data['source_type'] ?? null,
            'source_id' => $data['source_id'] ?? null,
            'status' => $shouldPost ? 'posted' : 'draft',
            'total_debit' => $totals['total_debit'],
            'total_credit' => $totals['total_credit'],
            'created_by' => $actor?->getKey(),
            'posted_by' => $shouldPost ? $actor?->getKey() : null,
            'posted_at' => $shouldPost ? now() : null,
        ]);

        foreach ($data['lines'] as $index => $line) {
            $entry->lines()->create([
                'chart_of_account_id' => $line['chart_of_account_id'],
                'line_number' => $index + 1,
                'description' => $line['description'] ?? null,
                'debit' => number_format(
                    (float) $line['debit'],
                    2,
                    '.',
                    ''
                ),
                'credit' => number_format(
                    (float) $line['credit'],
                    2,
                    '.',
                    ''
                ),
            ]);
        }

        $entry->load('lines');

        $this->auditService->log(
            $entry,
            $shouldPost ? 'posted' : 'created',
            null,
            $entry->toArray(),
            $shouldPost
                ? 'System-generated journal entry created and posted.'
                : 'Journal entry created.',
            $metadata,
            $actor,
            $companyId,
            $data['branch_id'] ?? null
        );

        return $entry->load([
            'lines.account',
            'branch',
            'fiscalYear',
            'accountingPeriod',
            'creator',
            'poster',
        ]);
    }

    /**
     * Validate account ownership and entry permissions.
     */
    protected function validateAccounts(
        array $lines,
        string $companyId,
        bool $isManual
    ): void {
        $accountIds = collect($lines)
            ->pluck('chart_of_account_id')
            ->unique()
            ->values();

        $query = ChartOfAccount::where('company_id', $companyId)
            ->whereIn('id', $accountIds)
            ->where('status', true);

        if ($isManual) {
            $query->where('allow_manual_entries', true)
                ->where('is_control_account', false);
        }

        $accounts = $query->get();

        if ($accounts->count() !== $accountIds->count()) {
            throw ValidationException::withMessages([
                'lines' => $isManual
                    ? 'One or more accounts are invalid, inactive, or do not allow manual entries.'
                    : 'One or more accounts are invalid or inactive for this company.',
            ]);
        }
    }
}
