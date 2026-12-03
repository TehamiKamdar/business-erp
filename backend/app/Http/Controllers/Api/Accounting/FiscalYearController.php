<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FiscalYearController extends Controller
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

    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'closed'])],
            'is_current' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $years = FiscalYear::where('company_id', $companyId)
            ->withCount(['accountingPeriods', 'journalEntries'])
            ->with('accountingPeriods')
            ->when(
                $filters['status'] ?? null,
                fn ($q, $value) => $q->where('status', $value)
            )
            ->when(
                array_key_exists('is_current', $filters),
                fn ($q) => $q->where('is_current', $filters['is_current'])
            )
            ->when(
                $filters['search'] ?? null,
                fn ($q, $value) => $q->where('name', 'like', "%{$value}%")
            )
            ->orderByDesc('start_date')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $years,
        ]);
    }


    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('fiscal_years', 'name')
                    ->where('company_id', $companyId),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'period_type' => [
                'required',
                Rule::in([
                    'every_month',
                    'every_two_months',
                    'every_three_months',
                    'every_four_months',
                    'every_six_months',
                    'yearly',
                    'custom',
                ]),
            ],
            'is_current' => ['sometimes', 'boolean'],

            // Custom periods
            'periods' => [
                Rule::requiredIf($request->input('period_type') === 'custom'),
                'array',
                'min:1',
            ],
            'periods.*.name' => ['required_with:periods', 'string', 'max:100'],
            'periods.*.start_date' => ['required_with:periods', 'date'],
            'periods.*.end_date' => [
                'required_with:periods',
                'date',
                'after_or_equal:periods.*.start_date',
            ],
        ]);

        $startDate = Carbon::parse($validated['start_date'])->startOfDay();
        $endDate = Carbon::parse($validated['end_date'])->startOfDay();

        // Check overlapping fiscal years
        $overlapExists = FiscalYear::where('company_id', $companyId)
            ->whereDate('start_date', '<=', $endDate->toDateString())
            ->whereDate('end_date', '>=', $startDate->toDateString())
            ->exists();

        abort_if($overlapExists, 422, 'Fiscal year dates overlap with an existing fiscal year.');

        $periodMonths = [
            'every_month' => 1,
            'every_two_months' => 2,
            'every_three_months' => 3,
            'every_four_months' => 4,
            'every_six_months' => 6,
            'yearly' => 12,
        ];

        $customPeriods = [];

        if ($validated['period_type'] === 'custom') {
            $customPeriods = collect($validated['periods'])
                ->sortBy('start_date')
                ->values();

            $previousEndDate = null;

            foreach ($customPeriods as $period) {
                $periodStart = Carbon::parse($period['start_date'])->startOfDay();
                $periodEnd = Carbon::parse($period['end_date'])->startOfDay();

                abort_if(
                    $periodStart->lt($startDate) || $periodEnd->gt($endDate),
                    422,
                    'Custom accounting period dates must be within the fiscal year.'
                );

                abort_if(
                    $previousEndDate && $periodStart->lte($previousEndDate),
                    422,
                    'Custom accounting periods cannot overlap.'
                );

                $previousEndDate = $periodEnd;
            }

            // Ensure custom periods cover the complete fiscal year
            abort_if(
                Carbon::parse($customPeriods->first()['start_date'])->toDateString()
                    !== $startDate->toDateString(),
                422,
                'Custom periods must start from the fiscal year start date.'
            );

            abort_if(
                Carbon::parse($customPeriods->last()['end_date'])->toDateString()
                    !== $endDate->toDateString(),
                422,
                'Custom periods must end on the fiscal year end date.'
            );

            // Ensure there are no gaps between custom periods
            for ($i = 1; $i < $customPeriods->count(); $i++) {
                $previousEnd = Carbon::parse($customPeriods[$i - 1]['end_date']);
                $currentStart = Carbon::parse($customPeriods[$i]['start_date']);

                abort_if(
                    !$currentStart->isSameDay($previousEnd->copy()->addDay()),
                    422,
                    'Custom accounting periods must be continuous without gaps.'
                );
            }
        }

        return DB::transaction(function () use (
            $validated,
            $companyId,
            $startDate,
            $endDate,
            $periodMonths,
            $customPeriods
        ) {
            if ($validated['is_current'] ?? false) {
                FiscalYear::where('company_id', $companyId)
                    ->update(['is_current' => false]);
            }

            $periodStatus = $endDate->lt(now()->startOfYear())
                ? 'closed'
                : ($startDate->gt(now()->endOfYear()) ? 'upcoming' : 'open');

            $year = FiscalYear::create([
                'company_id' => $companyId,
                'name' => $validated['name'],
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'period_type' => $validated['period_type'],
                'is_current' => $validated['is_current'] ?? false,
                'status' => $periodStatus,
            ]);

            $generatedPeriods = [];

            if ($validated['period_type'] === 'custom') {
                foreach ($customPeriods as $index => $period) {
                    $generatedPeriods[] = [
                        'fiscal_year_id' => $year->id,
                        'period_number' => $index + 1,
                        'name' => $period['name'],
                        'start_date' => $period['start_date'],
                        'end_date' => $period['end_date'],
                        'status' => $periodStatus,
                    ];
                }
            } else {
                $months = $periodMonths[$validated['period_type']];

                $currentStart = $startDate->copy();
                $periodNumber = 1;

                while ($currentStart->lte($endDate)) {
                    $currentEnd = $currentStart->copy()
                        ->addMonthsNoOverflow($months)
                        ->subDay();

                    if ($currentEnd->gt($endDate)) {
                        $currentEnd = $endDate->copy();
                    }

                    $periodName = $months === 1
                        ? $currentStart->format('F Y')
                        : $currentStart->format('d M Y') . ' - ' . $currentEnd->format('d M Y');

                    $generatedPeriods[] = [
                        'fiscal_year_id' => $year->id,
                        'period_number' => $periodNumber,
                        'name' => $periodName,
                        'start_date' => $currentStart->toDateString(),
                        'end_date' => $currentEnd->toDateString(),
                        'status' => $periodStatus,
                    ];

                    $currentStart = $currentEnd->copy()->addDay();
                    $periodNumber++;
                }
            }

            foreach ($generatedPeriods as $periodData) {
                $period = AccountingPeriod::create($periodData);

                $this->auditService->log(
                    $period,
                    'created',
                    null,
                    $period->toArray(),
                    'Accounting period created automatically'
                );
            }

            $this->auditService->log(
                $year,
                'created',
                null,
                $year->toArray(),
                'Fiscal year created with accounting periods'
            );

            return response()->json([
                'message' => 'Fiscal year and accounting periods created successfully.',
                'data' => $year->load('accountingPeriods'),
            ], 201);
        });
    }


    public function show(string $yearId)
    {
        $year = FiscalYear::where('company_id', $this->companyId())
            ->with([
                'accountingPeriods' => fn ($q) => $q->orderBy('period_number'),
            ])
            ->withCount('journalEntries')
            ->findOrFail($yearId);

        return response()->json([
            'success' => true,
            'data' => $year,
        ]);
    }

    public function update(Request $request, string $yearId)
    {
        $companyId = $this->companyId();

        $year = FiscalYear::where('company_id', $companyId)
            ->findOrFail($yearId);

        abort_if($year->status !== 'open', 422, 'Only open fiscal years can be updated.');

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('fiscal_years', 'name')
                    ->where('company_id', $companyId)
                    ->ignore($year->id),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_current' => ['required', 'boolean'],
        ]);

        $overlap = FiscalYear::where('company_id', $companyId)
            ->where('id', '!=', $year->id)
            ->whereDate('start_date', '<=', $validated['end_date'])
            ->whereDate('end_date', '>=', $validated['start_date'])
            ->exists();

        abort_if($overlap, 422, 'Fiscal year dates overlap with another fiscal year.');

        $periodOutsideYear = AccountingPeriod::where('fiscal_year_id', $year->id)
            ->where(function ($q) use ($validated) {
                $q->whereDate('start_date', '<', $validated['start_date'])
                    ->orWhereDate('end_date', '>', $validated['end_date']);
            })
            ->exists();

        abort_if(
            $periodOutsideYear,
            422,
            'Updated fiscal year dates must contain all existing accounting periods.'
        );

        abort_if(
            $year->journalEntries()->exists(),
            422,
            'Fiscal year cannot be updated because journal entries already exist.'
        );

        $oldValues = $year->getOriginal();

        DB::transaction(function () use ($year, $validated, $companyId, $oldValues) {
            if ($validated['is_current']) {
                FiscalYear::where('company_id', $companyId)
                    ->where('id', '!=', $year->id)
                    ->update(['is_current' => false]);
            }

            $year->update($validated);

            $this->auditService->log(
                $year,
                'updated',
                $oldValues,
                $year->fresh()->toArray(),
                'Fiscal year updated'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Fiscal year updated successfully.',
            'data' => $year->fresh(),
        ]);
    }

    public function close(string $yearId)
    {
        $year = FiscalYear::where('company_id', $this->companyId())
            ->with('accountingPeriods')
            ->findOrFail($yearId);

        abort_if($year->status !== 'open', 422, 'Fiscal year is not open.');

        abort_if(
            $year->accountingPeriods->isEmpty(),
            422,
            'Create accounting periods before closing the fiscal year.'
        );

        abort_if(
            $year->accountingPeriods->contains('status', 'open'),
            422,
            'All accounting periods must be closed or locked first.'
        );

        abort_if(
            $year->journalEntries()->where('status', 'draft')->exists(),
            422,
            'Fiscal year has draft journal entries. Post or resolve them first.'
        );

        DB::transaction(function () use ($year) {
            $oldValues = $year->getOriginal();

            $year->update([
                'status' => 'closed',
                'is_current' => false,
            ]);

            $this->auditService->log(
                $year,
                'closed',
                $oldValues,
                $year->fresh()->toArray(),
                'Fiscal year closed'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Fiscal year closed successfully.',
            'data' => $year->fresh(),
        ]);
    }

    public function reopen(string $yearId)
    {
        $year = FiscalYear::where('company_id', $this->companyId())
            ->findOrFail($yearId);

        abort_if($year->status !== 'closed', 422, 'Only closed fiscal years can be reopened.');

        DB::transaction(function () use ($year) {
            $oldValues = $year->getOriginal();

            $year->update([
                'status' => 'open',
                'is_current' => false,
            ]);

            $this->auditService->log(
                $year,
                'reopened',
                $oldValues,
                $year->fresh()->toArray(),
                'Fiscal year reopened'
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Fiscal year reopened successfully.',
            'data' => $year->fresh(),
        ]);
    }
}