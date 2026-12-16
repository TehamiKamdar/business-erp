<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeEmergencyContactController extends Controller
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

        abort_unless($companyIds->count() === 1, 403);

        return $companyIds->first();
    }

    public function index($employeeId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $contacts = $employee->emergencyContacts()
            ->orderByDesc('is_primary')
            ->latest()
            ->paginate(15);

        return response()->json([
            'data' => $contacts,
        ]);
    }

    public function store(Request $request, $employeeId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'relationship' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $contact = DB::transaction(function () use (
            $employeeId,
            $companyId,
            $validated
        ) {
            $employee = Employee::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employeeId);

            $isPrimary = $validated['is_primary'] ?? false;

            if ($isPrimary) {
                $this->clearPrimaryContact($employee, $companyId);
            }

            $contact = $employee->emergencyContacts()->create($validated);

            $this->audit->log(
                $contact,
                'created',
                null,
                $contact->only([
                    'name',
                    'relationship',
                    'phone',
                    'email',
                    'address',
                    'is_primary',
                ]),
                'Employee emergency contact created.',
                ['employee_id' => $employee->id],
                auth()->user(),
                $companyId,
                null
            );

            return $contact;
        });

        return response()->json([
            'message' => 'Emergency contact created successfully.',
            'data' => $contact,
        ], 201);
    }

    public function show($employeeId, $contactId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $contact = $employee->emergencyContacts()
            ->findOrFail($contactId);

        return response()->json([
            'data' => $contact,
        ]);
    }

    public function update(Request $request, $employeeId, $contactId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $contact = $employee->emergencyContacts()
            ->findOrFail($contactId);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'relationship' => ['sometimes', 'required', 'string', 'max:100'],
            'phone' => ['sometimes', 'required', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $contact = DB::transaction(function () use (
            $employeeId,
            $contactId,
            $companyId,
            $validated
        ) {
            $employee = Employee::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employeeId);

            $contact = $employee->emergencyContacts()
                ->lockForUpdate()
                ->findOrFail($contactId);

            $oldValues = (array) $contact->only([
                'name',
                'relationship',
                'phone',
                'email',
                'address',
                'is_primary',
            ]);

            if (($validated['is_primary'] ?? false) === true) {
                $this->clearPrimaryContact(
                    $employee,
                    $companyId,
                    $contact->id
                );
            }

            $contact->update($validated);

            $newValues = (array) $contact->fresh()->only([
                'name',
                'relationship',
                'phone',
                'email',
                'address',
                'is_primary',
            ]);

            $this->audit->log(
                $contact,
                'updated',
                $oldValues,
                $newValues,
                'Employee emergency contact updated.',
                ['employee_id' => $employee->id],
                auth()->user(),
                $companyId,
                null
            );

            return $contact->fresh();
        });

        return response()->json([
            'message' => 'Emergency contact updated successfully.',
            'data' => $contact,
        ]);
    }

    public function destroy($employeeId, $contactId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        DB::transaction(function () use (
            $employee,
            $employeeId,
            $contactId,
            $companyId
        ) {
            $lockedEmployee = Employee::where('company_id', $companyId)
                ->lockForUpdate()
                ->findOrFail($employeeId);

            $contact = $lockedEmployee->emergencyContacts()
                ->lockForUpdate()
                ->findOrFail($contactId);

            $oldValues = (array) $contact->only([
                'name',
                'relationship',
                'phone',
                'email',
                'address',
                'is_primary',
            ]);

            $this->audit->log(
                $contact,
                'deleted',
                $oldValues,
                null,
                'Employee emergency contact deleted.',
                ['employee_id' => $lockedEmployee->id],
                auth()->user(),
                $companyId,
                null
            );

            $contact->delete();
        });

        return response()->json([
            'message' => 'Emergency contact deleted successfully.',
        ]);
    }

    private function clearPrimaryContact(
        Employee $employee,
        string $companyId,
        ?string $exceptContactId = null
    ): void {
        $query = $employee->emergencyContacts()
            ->where('is_primary', true);

        if ($exceptContactId !== null) {
            $query->where('id', '!=', $exceptContactId);
        }

        $primaryContacts = $query->lockForUpdate()->get();

        foreach ($primaryContacts as $primaryContact) {
            $oldValues = $primaryContact->only([
                'name',
                'relationship',
                'phone',
                'email',
                'address',
                'is_primary',
            ]);

            $primaryContact->update([
                'is_primary' => false,
            ]);

            $newValues = $primaryContact->fresh()->only([
                'name',
                'relationship',
                'phone',
                'email',
                'address',
                'is_primary',
            ]);

            $this->audit->log(
                $primaryContact,
                'updated',
                $oldValues,
                $newValues,
                'Employee primary emergency contact changed.',
                ['employee_id' => $employee->id],
                auth()->user(),
                $companyId,
                null
            );
        }
    }
}
