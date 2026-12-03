<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Models\AccountingPeriod;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountingPeriodController extends Controller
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

    private function fiscalYear(string $yearId): FiscalYear
    {
        return FiscalYear::where('company_id', $this->companyId())
            ->findOrFail($yearId);
    }

    public function index(Request $request)
    {
        $filters = $request->validate([
            'fiscal_year_id' => ['required', 'uuid'],
            'status' => ['nullable', Rule::in(['open', 'closed', 'locked'])],
        ]);

        $year = $this->fiscalYear($filters['fiscal_year_id']);

        $periods = AccountingPeriod::where('fiscal_year_id', $year->id)
            ->withCount('journalEntries')
            ->when(
                $filters['status'] ?? null,
                fn ($q, $value) => $q->where('status', $value)
            )
            ->orderBy('period_number')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $periods,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'uuid', 'exists:fiscal_years,id'],
            'period_number' => ['required', 'integer', 'min:1', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        $year = $this->fiscalYear($validated['fiscal_year_id']);

        abort_if($year->status !== 'open', 422, 'Accounting periods can only be added to an open fiscal year.');

        abort_if(
            $validated['start_date'] < \Carbon\Carbon::parse($year->start_date)->format('Y-m-d') ||
            $validated['end_date'] > \Carbon\Carbon::parse($year->end_date)->format('Y-m-d'),
            422,
            'Accounting period dates must be within the fiscal year.'
        );

        $numberExists = AccountingPeriod::where('fiscal_year_id', $year->id)
            ->where('period_number', $validated['period_number'])
            ->exists();

        abort_if($numberExists, 422, 'This period number already exists in the fiscal year.');

        $overlap = AccountingPeriod::where('fiscal_year_id', $year->id)
            ->whereDate('start_date', '<=', $validated['end_date'])
            ->whereDate('end_date', '>=', $validated['start_date'])
            ->exists();

        abort_if($overlap, 422, 'Accounting period dates overlap with another period.');

        $period = DB::transaction(function () use ($validated) {
            $period = AccountingPeriod::create([
                'fiscal_year_id' => $validated['fiscal_year_id'],
                'period_number' => $validated['period_number'],
                'name' => $validated['name'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'status' => 'open',
            ]);

            $this->auditService->log(
                $period,
                'created',
                null,
                $period->toArray(),
                'Accounting period created'
            );

            return $period;
        });

        return response()->json([
            'success' => true,
            'message' => 'Accounting period created successfully.',
            'data' => $period,
        ], 201);
    }

    public function show(string $periodId)
    {
        $period = AccountingPeriod::whereHas('fiscalYear', function ($q) {
                $q->where('company_id', $this->companyId());
            })
            ->with('fiscalYear')
            ->withCount('journalEntries')
            ->findOrFail($periodId);

        return response()->json([
            'success' => true,
            'data' => $period,
        ]);
    }

    public function update(Request $request, string $periodId)
    {
        $period = AccountingPeriod::whereHas('fiscalYear', function ($q) {
                $q->where('company_id', $this->companyId());
            })
            ->with('fiscalYear')
            ->findOrFail($periodId);

        abort_if($period->status !== 'open', 422, 'Only open accounting periods can be updated.');

        abort_if(
            $period->journalEntries()->exists(),
            422,
            'Accounting period cannot be updated because journal entries already exist.'
        );

        abort_if(
            $period->fiscalYear->status !== 'open',
            422,
            'The parent fiscal year is not open.'
        );

        $validated = $request->validate([
            'period_number' => [
                'required',
                'integer',
                'min:1',
                'max:255',
                Rule::unique('accounting_periods', 'period_number')
                    ->where('fiscal_year_id', $period->fiscal_year_id)
                    ->ignore($period->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
        ]);

        abort_if(
            $validated['start_date'] < $period->fiscalYear->start_date->format('Y-m-d') ||
            $validated['end_date'] > $period->fiscalYear->end_date->format('Y-m-d'),
            422,
            'Accounting period dates must be within the fiscal year.'
        );

        $overlap = AccountingPeriod::where('fiscal_year_id', $period->fiscal_year_id)
            ->where('id', '!=', $period->id)
            ->whereDate('start_date', '<=', $validated['end_date'])
            ->whereDate('end_date', '>=', $validated['start_date'])
            ->exists();

        abort_if($overlap, 422, 'Accounting period dates overlap with another period.');

        $oldValues = $period->getOriginal();

        $period->update($validated);

        $this->auditService->log(
            $period,
            'updated',
            $oldValues,
            $period->fresh()->toArray(),
            'Accounting period updated'
        );

        return response()->json([
            'success' => true,
            'message' => 'Accounting period updated successfully.',
            'data' => $period->fresh(),
        ]);
    }

    public function close(string $periodId)
    {
        $period = AccountingPeriod::whereHas('fiscalYear', function ($q) {
                $q->where('company_id', $this->companyId())
                    ->where('status', 'open');
            })
            ->findOrFail($periodId);

        abort_if($period->status !== 'open', 422, 'Only open accounting periods can be closed.');

        abort_if(
            $period->journalEntries()->where('status', 'draft')->exists(),
            422,
            'This period contains draft journal entries. Resolve them before closing.'
        );

        DB::transaction(function () use ($period) {
            $oldValues = $period->getOriginal();

            $period->update(['status' => 'closed']);

            $this->auditService->log(
                $period,
                'closed',
                null,
                $period->toArray(),
                'Accounting period closed'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Accounting period closed successfully.',
            'data' => $period->fresh(),
        ]);
    }

    public function lock(string $periodId)
    {
        $period = AccountingPeriod::whereHas('fiscalYear', function ($q) {
                $q->where('company_id', $this->companyId());
            })
            ->findOrFail($periodId);

        abort_if($period->status !== 'closed', 422, 'Only closed accounting periods can be locked.');

        DB::transaction(function () use ($period) {
            $oldValues = $period->getOriginal();

            $period->update(['status' => 'locked']);

            $this->auditService->log(
                $period,
                'locked',
                $oldValues,
                $period->fresh()->toArray(),
                'Accounting period locked'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Accounting period locked successfully.',
            'data' => $period->fresh(),
        ]);
    }

    public function reopen(string $periodId)
    {
        $period = AccountingPeriod::whereHas('fiscalYear', function ($q) {
                $q->where('company_id', $this->companyId())
                    ->where('status', 'open');
            })
            ->findOrFail($periodId);

        abort_if($period->status !== 'closed', 422, 'Only closed accounting periods can be reopened.');

        DB::transaction(function () use ($period) {
            $oldValues = $period->getOriginal();

            $period->update(['status' => 'open']);

            $this->auditService->log(
                $period,
                'reopened',
                $oldValues,
                $period->fresh()->toArray(),
                'Accounting period reopened'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Accounting period reopened successfully.',
            'data' => $period->fresh(),
        ]);
    }
}