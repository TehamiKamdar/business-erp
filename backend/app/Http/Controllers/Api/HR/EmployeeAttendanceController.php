<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeAttendanceController extends Controller
{
    public function __construct(
        protected AuditService $audit
    ) {}

    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->distinct()
            ->pluck('company_id');

        abort_if(
            $companyIds->count() !== 1,
            403,
            'Unable to determine company.'
        );

        return $companyIds->first();
    }

    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'branch_id' => [
                'sometimes',
                'uuid',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId),
            ],
            'employee_id' => [
                'sometimes',
                'uuid',
                Rule::exists('employees', 'id')
                    ->where('company_id', $companyId),
            ],
            'attendance_date' => ['sometimes', 'date'],
            'from_date' => ['sometimes', 'date'],
            'to_date' => [
                'sometimes',
                'date',
                'after_or_equal:from_date',
            ],
            'status' => [
                'sometimes',
                Rule::in([
                    'present',
                    'absent',
                    'late',
                    'half_day',
                    'on_leave',
                ]),
            ],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $accessibleBranchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

        $query = EmployeeAttendance::where('company_id', $companyId)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->with([
                'employee:id,employee_code,first_name,last_name',
                'branch:id,name,code',
                'recordedBy:id,name',
            ]);

        if (isset($validated['branch_id'])) {
            $query->where('branch_id', $validated['branch_id']);
        }

        if (isset($validated['employee_id'])) {
            $query->where('employee_id', $validated['employee_id']);
        }

        if (isset($validated['attendance_date'])) {
            $query->whereDate(
                'attendance_date',
                $validated['attendance_date']
            );
        }

        if (isset($validated['from_date'])) {
            $query->whereDate(
                'attendance_date',
                '>=',
                $validated['from_date']
            );
        }

        if (isset($validated['to_date'])) {
            $query->whereDate(
                'attendance_date',
                '<=',
                $validated['to_date']
            );
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $attendances = $query
            ->orderByDesc('attendance_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'message' => 'Employee attendance retrieved successfully.',
            'data' => $attendances,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            'employee_id' => [
                'required',
                'uuid',
                Rule::exists('employees', 'id')
                    ->where('company_id', $companyId),
            ],

            'branch_id' => [
                'required',
                'uuid',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'attendance_date' => [
                'required',
                'date',
            ],

            'check_in_at' => [
                'nullable',
                'date',
            ],

            'check_out_at' => [
                'nullable',
                'date',
                'after:check_in_at',
            ],

            'status' => [
                'required',
                Rule::in([
                    'present',
                    'absent',
                    'late',
                    'half_day',
                    'on_leave',
                ]),
            ],

            'late_minutes' => ['sometimes', 'integer', 'min:0'],
            'early_leaving_minutes' => ['sometimes', 'integer', 'min:0'],

            'notes' => ['nullable', 'string'],
        ]);

        // Verify user has access to the selected branch
        $hasBranchAccess = auth()->user()
            ->branches()
            ->where('branches.id', $validated['branch_id'])
            ->exists();

        abort_unless($hasBranchAccess, 403, 'You do not have access to this branch.');

        // Verify employee belongs to the selected branch
        $employee = Employee::where('company_id', $companyId)
            ->with('user')
            ->findOrFail($validated['employee_id']);

        $employeeAssignedToBranch = $employee->user()
            ->whereHas('branches', function ($query) use ($validated) {
                $query->where('branches.id', $validated['branch_id']);
            })
            ->exists();

        abort_unless(
            $employeeAssignedToBranch,
            422,
            'Employee is not assigned to the selected branch.'
        );

        // Check-in and check-out must belong to attendance date
        foreach (['check_in_at', 'check_out_at'] as $field) {
            if (
                !empty($validated[$field]) &&
                Carbon::parse($validated[$field])->toDateString() !==
                    Carbon::parse($validated['attendance_date'])->toDateString()
            ) {
                return response()->json([
                    'message' => "{$field} must belong to the attendance date.",
                ], 422);
            }
        }

        // Calculate worked minutes
        $workedMinutes = 0;

        if (
            !empty($validated['check_in_at']) &&
            !empty($validated['check_out_at'])
        ) {
            $workedMinutes = Carbon::parse($validated['check_in_at'])
                ->diffInMinutes(Carbon::parse($validated['check_out_at']));
        }

        $attendance = DB::transaction(function () use (
            $validated,
            $companyId,
            $workedMinutes
        ) {
            $attendance = EmployeeAttendance::create([
                'company_id' => $companyId,
                'branch_id' => $validated['branch_id'],
                'employee_id' => $validated['employee_id'],
                'attendance_date' => $validated['attendance_date'],
                'check_in_at' => $validated['check_in_at'] ?? null,
                'check_out_at' => $validated['check_out_at'] ?? null,
                'status' => $validated['status'],
                'late_minutes' => $validated['late_minutes'] ?? 0,
                'early_leaving_minutes' => $validated['early_leaving_minutes'] ?? 0,
                'worked_minutes' => $workedMinutes,
                'source' => 'manual',
                'notes' => $validated['notes'] ?? null,
                'recorded_by' => auth()->id(),
            ]);

            $this->audit->log(
                $attendance,
                'created',
                null,
                (array) $attendance->only([
                    'company_id',
                    'branch_id',
                    'employee_id',
                    'attendance_date',
                    'check_in_at',
                    'check_out_at',
                    'status',
                    'late_minutes',
                    'early_leaving_minutes',
                    'worked_minutes',
                    'source',
                    'notes',
                    'recorded_by',
                ]),
                'Employee attendance recorded manually.',
                [],
                auth()->user(),
                $companyId,
                $validated['branch_id']
            );

            return $attendance;
        });

        return response()->json([
            'message' => 'Employee attendance recorded successfully.',
            'data' => $attendance->load([
                'employee:id,employee_code,first_name,last_name',
                'branch:id,name,code',
                'recordedBy:id,name',
            ]),
        ], 201);
    }

    public function show($id)
    {
        $companyId = $this->companyId();

        $accessibleBranchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

        $attendance = EmployeeAttendance::where('company_id', $companyId)
            ->whereIn('branch_id', $accessibleBranchIds)
            ->with([
                'employee:id,employee_code,first_name,last_name,department_id,designation_id',
                'employee.department:id,name',
                'employee.designation:id,name',
                'branch:id,name,code',
                'recordedBy:id,name',
            ])
            ->findOrFail($id);

        return response()->json([
            'message' => 'Employee attendance retrieved successfully.',
            'data' => $attendance,
        ]);
    }

    public function update(Request $request, $id)
    {
        $companyId = $this->companyId();

        $accessibleBranchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

        $validated = $request->validate([
            'branch_id' => [
                'sometimes',
                'required',
                'uuid',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'check_in_at' => ['sometimes', 'nullable', 'date'],
            'check_out_at' => ['sometimes', 'nullable', 'date'],

            'status' => [
                'sometimes',
                'required',
                Rule::in([
                    'present',
                    'absent',
                    'late',
                    'half_day',
                    'on_leave',
                ]),
            ],

            'late_minutes' => ['sometimes', 'integer', 'min:0'],
            'early_leaving_minutes' => ['sometimes', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $attendance = DB::transaction(function () use (
            $validated,
            $companyId,
            $accessibleBranchIds,
            $id
        ) {
            $attendance = EmployeeAttendance::where('company_id', $companyId)
                ->whereIn('branch_id', $accessibleBranchIds)
                ->lockForUpdate()
                ->findOrFail($id);

            $oldValues = (array) $attendance->only([
                'branch_id',
                'check_in_at',
                'check_out_at',
                'status',
                'late_minutes',
                'early_leaving_minutes',
                'worked_minutes',
                'notes',
            ]);

            $newBranchId = $validated['branch_id'] ?? $attendance->branch_id;

            // Verify selected branch access
            if (isset($validated['branch_id'])) {
                abort_unless(
                    $accessibleBranchIds->contains($newBranchId),
                    403,
                    'You do not have access to this branch.'
                );

                // Verify employee is assigned to the selected branch
                $employee = Employee::where('company_id', $companyId)
                    ->with('user')
                    ->findOrFail($attendance->employee_id);

                $employeeAssignedToBranch = $employee->user()
                    ->whereHas('branches', function ($query) use ($newBranchId) {
                        $query->where('branches.id', $newBranchId);
                    })
                    ->exists();

                abort_unless(
                    $employeeAssignedToBranch,
                    422,
                    'Employee is not assigned to the selected branch.'
                );
            }

            $checkIn = array_key_exists('check_in_at', $validated)
                ? $validated['check_in_at']
                : $attendance->check_in_at;

            $checkOut = array_key_exists('check_out_at', $validated)
                ? $validated['check_out_at']
                : $attendance->check_out_at;

            // Validate check-in and check-out dates
            foreach ([$checkIn, $checkOut] as $dateTime) {
                if (
                    $dateTime &&
                    Carbon::parse($dateTime)->toDateString() !==
                        Carbon::parse($attendance->attendance_date)->toDateString()
                ) {
                    abort(422, 'Check-in and check-out must belong to the attendance date.');
                }
            }

            // Check-out must be after check-in
            if (
                $checkIn &&
                $checkOut &&
                Carbon::parse($checkOut)->lessThanOrEqualTo(Carbon::parse($checkIn))
            ) {
                abort(422, 'Check-out must be after check-in.');
            }

            $attendance->fill($validated);

            $attendance->worked_minutes = (
                $checkIn && $checkOut
            )
                ? (int) Carbon::parse($checkIn)
                    ->diffInMinutes(Carbon::parse($checkOut))
                : 0;

            $attendance->save();

            $newValues = (array) $attendance->fresh()->only([
                'branch_id',
                'check_in_at',
                'check_out_at',
                'status',
                'late_minutes',
                'early_leaving_minutes',
                'worked_minutes',
                'notes',
            ]);

            app(AuditService::class)->log(
                $attendance,
                'updated',
                $oldValues,
                $newValues,
                'Employee attendance updated.',
                [],
                auth()->user(),
                $companyId,
                $attendance->branch_id
            );

            return $attendance->fresh();
        });

        return response()->json([
            'message' => 'Employee attendance updated successfully.',
            'data' => $attendance->load([
                'employee:id,employee_code,first_name,last_name',
                'branch:id,name,code',
                'recordedBy:id,name',
            ]),
        ]);
    }

    public function bulkStore(Request $request)
    {
        $companyId = $this->companyId();

        $accessibleBranchIds = auth()->user()
            ->branches()
            ->pluck('branches.id');

        $validated = $request->validate([
            'branch_id' => [
                'required',
                'uuid',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'attendance_date' => [
                'required',
                'date',
            ],

            'records' => [
                'required',
                'array',
                'min:1',
            ],

            'records.*.employee_id' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('employees', 'id')
                    ->where('company_id', $companyId),
            ],

            'records.*.status' => [
                'required',
                Rule::in([
                    'present',
                    'absent',
                    'late',
                    'half_day',
                    'on_leave',
                ]),
            ],

            'records.*.check_in_at' => [
                'nullable',
                'date',
            ],

            'records.*.check_out_at' => [
                'nullable',
                'date',
            ],

            'records.*.late_minutes' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'records.*.early_leaving_minutes' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'records.*.notes' => [
                'nullable',
                'string',
            ],
        ]);

        $branchId = $validated['branch_id'];
        $attendanceDate = Carbon::parse(
            $validated['attendance_date']
        )->toDateString();

        abort_unless(
            $accessibleBranchIds->contains($branchId),
            403,
            'You do not have access to this branch.'
        );

        $savedAttendances = DB::transaction(function () use (
            $validated,
            $companyId,
            $branchId,
            $attendanceDate
        ) {
            $employeeIds = collect($validated['records'])
                ->pluck('employee_id');

            $employees = Employee::where('company_id', $companyId)
                ->whereIn('id', $employeeIds)
                ->with('user')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($employees->count() !== $employeeIds->count()) {
                abort(422, 'One or more employees could not be found.');
            }

            foreach ($employees as $employee) {
                $assignedToBranch = $employee->user
                    && $employee->user->branches()
                        ->where('branches.id', $branchId)
                        ->exists();

                abort_unless(
                    $assignedToBranch,
                    422,
                    "Employee {$employee->employee_code} is not assigned to the selected branch."
                );
            }

            // Duplicate attendance check
            $existingEmployeeIds = EmployeeAttendance::where(
                'company_id',
                $companyId
            )
                ->where('branch_id', $branchId)
                ->where('attendance_date', $attendanceDate)
                ->whereIn('employee_id', $employeeIds)
                ->pluck('employee_id');

            abort_if(
                $existingEmployeeIds->isNotEmpty(),
                422,
                'Attendance already exists for one or more selected employees.'
            );

            $savedAttendances = [];

            foreach ($validated['records'] as $record) {
                $checkIn = $record['check_in_at'] ?? null;
                $checkOut = $record['check_out_at'] ?? null;

                if (
                    in_array($record['status'], ['absent', 'on_leave']) &&
                    ($checkIn || $checkOut)
                ) {
                    abort(
                        422,
                        'Absent or on-leave employees cannot have check-in or check-out times.'
                    );
                }

                if (
                    in_array($record['status'], ['present', 'late', 'half_day']) &&
                    !$checkIn
                ) {
                    abort(
                        422,
                        'Check-in time is required for present, late, and half-day attendance.'
                    );
                }

                foreach ([$checkIn, $checkOut] as $dateTime) {
                    if (
                        $dateTime &&
                        Carbon::parse($dateTime)->toDateString() !== $attendanceDate
                    ) {
                        abort(
                            422,
                            'Check-in and check-out must belong to the attendance date.'
                        );
                    }
                }

                if (
                    $checkIn &&
                    $checkOut &&
                    Carbon::parse($checkOut)->lessThanOrEqualTo(
                        Carbon::parse($checkIn)
                    )
                ) {
                    abort(422, 'Check-out must be after check-in.');
                }

                $workedMinutes = (
                    $checkIn && $checkOut
                )
                    ? (int) Carbon::parse($checkIn)
                        ->diffInMinutes(Carbon::parse($checkOut))
                    : 0;

                $attendance = EmployeeAttendance::create([
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'employee_id' => $record['employee_id'],
                    'attendance_date' => $attendanceDate,
                    'check_in_at' => $checkIn,
                    'check_out_at' => $checkOut,
                    'status' => $record['status'],
                    'late_minutes' => $record['late_minutes'] ?? 0,
                    'early_leaving_minutes' => $record['early_leaving_minutes'] ?? 0,
                    'worked_minutes' => $workedMinutes,
                    'source' => 'manual',
                    'notes' => $record['notes'] ?? null,
                    'recorded_by' => auth()->id(),
                ]);

                app(AuditService::class)->log(
                    $attendance,
                    'created',
                    null,
                    (array) $attendance->only([
                        'company_id',
                        'branch_id',
                        'employee_id',
                        'attendance_date',
                        'check_in_at',
                        'check_out_at',
                        'status',
                        'late_minutes',
                        'early_leaving_minutes',
                        'worked_minutes',
                        'source',
                        'notes',
                    ]),
                    'Employee attendance recorded in bulk.',
                    [],
                    auth()->user(),
                    $companyId,
                    $branchId
                );

                $savedAttendances[] = $attendance;
            }

            return $savedAttendances;
        });

        return response()->json([
            'message' => 'Attendance recorded successfully.',
            'total_records' => count($savedAttendances),
            'data' => collect($savedAttendances)->map(function ($attendance) {
                return $attendance->load([
                    'employee:id,employee_code,first_name,last_name',
                    'branch:id,name,code',
                    'recordedBy:id,name',
                ]);
            }),
        ], 201);
    }
}
