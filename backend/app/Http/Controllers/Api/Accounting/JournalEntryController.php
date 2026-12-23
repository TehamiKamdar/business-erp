<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Services\Accounting\JournalEntryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JournalEntryController extends Controller
{
    public function __construct(
        protected JournalEntryService $journalEntryService
    ) {}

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

    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $filters = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
            'fiscal_year_id' => ['nullable', 'uuid'],
            'accounting_period_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:draft,posted,reversed'],
            'from_date' => ['nullable', 'date'],
            'to_date' => [
                'nullable',
                'date',
                'after_or_equal:from_date',
            ],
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
                fn ($query, $value) => $query->whereDate(
                    'entry_date',
                    '>=',
                    $value
                )
            )
            ->when(
                $filters['to_date'] ?? null,
                fn ($query, $value) => $query->whereDate(
                    'entry_date',
                    '<=',
                    $value
                )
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

    /**
     * Display a single journal entry.
     */
    public function show(string $entryId)
    {
        $companyId = $this->companyId();

        $entry = JournalEntry::where('company_id', $companyId)
            ->with([
                'branch',
                'fiscalYear',
                'accountingPeriod',
                'creator',
                'poster',
                'lines.account',
            ])
            ->findOrFail($entryId);

        return response()->json([
            'success' => true,
            'data' => $entry,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid', 'exists:branches,id'],

            'fiscal_year_id' => [
                'required',
                'uuid',
                'exists:fiscal_years,id',
            ],

            'accounting_period_id' => [
                'required',
                'uuid',
                'exists:accounting_periods,id',
            ],

            'entry_number' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('journal_entries', 'entry_number')
                    ->where('company_id', $companyId),
            ],

            'entry_date' => ['required', 'date'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],

            'lines' => ['required', 'array', 'min:2'],

            'lines.*.chart_of_account_id' => [
                'required',
                'uuid',
                'distinct',
                'exists:chart_of_accounts,id',
            ],

            'lines.*.description' => [
                'nullable',
                'string',
                'max:255',
            ],

            'lines.*.debit' => [
                'required',
                'numeric',
                'min:0',
            ],

            'lines.*.credit' => [
                'required',
                'numeric',
                'min:0',
            ],
        ]);

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);
        }

        $journalEntry = $this->journalEntryService->createDraft(
            data: $validated,
            companyId: $companyId,
            actor: auth()->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Journal entry created successfully.',
            'data' => $journalEntry,
        ], 201);
    }

    /**
     * Update an existing draft journal entry.
     */
    public function update(Request $request, string $entryId)
    {
        $companyId = $this->companyId();

        $entry = JournalEntry::where('company_id', $companyId)
            ->findOrFail($entryId);

        if ($entry->status !== 'draft') {
            abort(422, 'Only draft journal entries can be updated.');
        }

        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid', 'exists:branches,id'],

            'fiscal_year_id' => [
                'required',
                'uuid',
                'exists:fiscal_years,id',
            ],

            'accounting_period_id' => [
                'required',
                'uuid',
                'exists:accounting_periods,id',
            ],

            'entry_number' => [
                'required',
                'string',
                'max:255',
                Rule::unique('journal_entries', 'entry_number')
                    ->where('company_id', $companyId)
                    ->ignore($entryId),
            ],

            'entry_date' => ['required', 'date'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],

            'lines' => ['required', 'array', 'min:2'],

            'lines.*.chart_of_account_id' => [
                'required',
                'uuid',
                'distinct',
                'exists:chart_of_accounts,id',
            ],

            'lines.*.description' => [
                'nullable',
                'string',
                'max:255',
            ],

            'lines.*.debit' => [
                'required',
                'numeric',
                'min:0',
            ],

            'lines.*.credit' => [
                'required',
                'numeric',
                'min:0',
            ],
        ]);

        if (!empty($validated['branch_id'])) {
            $this->authorizeBranch($validated['branch_id']);
        }

        $journalEntry = $this->journalEntryService->updateDraft(
            journalEntry: $entry,
            data: $validated,
            companyId: $companyId,
            actor: auth()->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Draft journal entry updated successfully.',
            'data' => $journalEntry,
        ]);
    }

    public function post(string $entryId)
    {
        $companyId = $this->companyId();

        $entry = JournalEntry::where('company_id', $companyId)
            ->findOrFail($entryId);

        $journalEntry = $this->journalEntryService->post(
            journalEntry: $entry,
            companyId: $companyId,
            actor: auth()->user()
        );

        return response()->json([
            'success' => true,
            'message' => 'Journal entry posted successfully.',
            'data' => $journalEntry,
        ]);
    }
}
