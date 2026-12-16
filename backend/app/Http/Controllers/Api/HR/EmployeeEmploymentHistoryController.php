<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use Illuminate\Http\Request;

class EmployeeEmploymentHistoryController extends Controller
{
    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->distinct()
            ->pluck('company_id');

        abort_if($companyIds->count() !== 1, 403, 'Unable to determine company.');

        return $companyIds->first();
    }

    private function employee(string $employeeId): Employee
    {
        return Employee::where('company_id', $this->companyId())
            ->findOrFail($employeeId);
    }

    public function index(Request $request, $employeeId)
    {
        $employee = $this->employee($employeeId);

        $histories = $employee->employmentHistories()
            ->with([
                'department:id,name',
                'designation:id,name',
                'changedBy:id,name',
            ])
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'message' => 'Employee employment history retrieved successfully.',
            'data' => $histories,
        ]);
    }

    public function show($employeeId, $historyId)
    {
        $employee = $this->employee($employeeId);

        $history = $employee->employmentHistories()
            ->with([
                'department:id,name',
                'designation:id,name',
                'changedBy:id,name',
            ])
            ->findOrFail($historyId);

        return response()->json([
            'message' => 'Employee employment history retrieved successfully.',
            'data' => $history,
        ]);
    }
}
