<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeBranchHistory;
use App\Models\EmployeeEmploymentHistory;
use App\Models\EmployeeStatusHistory;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    public function __construct(
        private AuditService $audit
    ) {}

    private function companyId()
    {
        $companyIds = auth()->user()
            ->branches()
            ->pluck('company_id')
            ->unique()
            ->values();

        abort_if($companyIds->count() !== 1, 403, 'Company context not found.');

        return $companyIds->first();
    }

    private function generateEmployeeCode(string $companyId): string
    {
        $prefix = 'EMP-';

        $lastCode = Employee::query()
            ->where('company_id', $companyId)
            ->where('employee_code', 'like', $prefix . '%')
            ->orderByDesc('employee_code')
            ->value('employee_code');

        $lastSequence = $lastCode
            ? (int) substr($lastCode, strlen($prefix))
            : 0;

        return $prefix . str_pad(
            $lastSequence + 1,
            4,
            '0',
            STR_PAD_LEFT
        );
    }

    public function index(Request $request)
    {
        $employees = Employee::where('company_id', $this->companyId())
            ->with([
                'user:id,name,email,status',
                'department:id,name,code',
                'designation:id,name,code',
                'user.branches:id,name,code',
            ])
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('employment_status', $request->status);
            })
            ->when($request->filled('department_id'), function ($query) use ($request) {
                $query->where('department_id', $request->department_id);
            })
            ->when($request->filled('designation_id'), function ($query) use ($request) {
                $query->where('designation_id', $request->designation_id);
            })
            ->latest()
            ->paginate(15);

        return response()->json($employees);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();

        $validated = $request->validate([
            // Login information
            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],

            // Employee information
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'gender' => ['nullable', 'string', 'max:50'],
            'date_of_birth' => ['nullable', 'date'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'national_id' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:50'],
            'country' => ['nullable', 'string', 'max:255'],
            'joining_date' => ['required', 'date'],
            'employment_status' => [
                'sometimes',
                'required',
                'string',
                Rule::in([
                    'active',
                    'inactive',
                    'on_leave',
                    'suspended',
                    'terminated',
                    'resigned',
                ]),
            ],
            'employment_type' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],

            // Department and designation
            'department_id' => [
                'nullable',
                'uuid',
                Rule::exists('departments', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', true),
            ],
            'designation_id' => [
                'nullable',
                'uuid',
                Rule::exists('designations', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', true),
            ],

            // Roles
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('roles', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            // Branch assignments
            'branch_ids' => ['required', 'array', 'min:1'],
            'branch_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'emergency_contacts' => [
                'sometimes',
                'array',
                function ($attribute, $value, $fail) {
                    $primaryCount = collect($value)
                        ->where('is_primary', true)
                        ->count();

                    if ($primaryCount > 1) {
                        $fail('Only one emergency contact can be primary.');
                    }
                },
            ],
            'emergency_contacts.*.name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['required', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:30'],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
            'emergency_contacts.*.address' => ['nullable', 'string'],
            'emergency_contacts.*.is_primary' => ['sometimes', 'boolean'],
        ]);

        $employee = DB::transaction(function () use ($validated, $companyId) {
            
            DB::table('companies')
                ->where('id', $companyId)
                ->lockForUpdate()
                ->first();

            $employeeCode = $this->generateEmployeeCode($companyId);

            $userName = trim(
                $validated['first_name'] . ' ' . ($validated['last_name'] ?? '')
            );

            // Create login account
            $user = User::create([
                'name' => $userName,
                'email' => $validated['email'],
                'password' => $validated['password'],
                'status' => in_array(
                    $validated['employment_status'] ?? 'active',
                    ['terminated', 'resigned', 'suspended'],
                    true
                ) ? 'inactive' : 'active',
            ]);

            // Assign roles and branches
            $user->roles()->sync($validated['role_ids']);
            $user->branches()->sync($validated['branch_ids']);

            // Create employee profile
            $employee = Employee::create([
                'company_id' => $companyId,
                'user_id' => $user->id,
                'employee_code' => $employeeCode,
                'department_id' => $validated['department_id'] ?? null,
                'designation_id' => $validated['designation_id'] ?? null,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'gender' => $validated['gender'] ?? null,
                'date_of_birth' => $validated['date_of_birth'] ?? null,
                'nationality' => $validated['nationality'] ?? null,
                'national_id' => $validated['national_id'] ?? null,
                'address' => $validated['address'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'postal_code' => $validated['postal_code'] ?? null,
                'country' => $validated['country'] ?? null,
                'joining_date' => $validated['joining_date'],
                'employment_status' => $validated['employment_status'] ?? 'active',
                'employment_type' => $validated['employment_type'] ?? 'full_time',
                'notes' => $validated['notes'] ?? null,
            ]);

            // Create initial employment history
            EmployeeEmploymentHistory::create([
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'designation_id' => $employee->designation_id,
                'employment_type' => $employee->employment_type,
                'effective_from' => $employee->joining_date,
                'change_type' => 'joining',
                'reason' => 'Initial employee joining.',
                'changed_by' => auth()->id(),
            ]);

            // Create initial status history
            EmployeeStatusHistory::create([
                'employee_id' => $employee->id,
                'old_status' => null,
                'new_status' => $employee->employment_status,
                'effective_date' => $employee->joining_date,
                'reason' => 'Initial employee status.',
                'changed_by' => auth()->id(),
            ]);

            // Create initial branch assignment history
            foreach ($validated['branch_ids'] as $branchId) {
                EmployeeBranchHistory::create([
                    'employee_id' => $employee->id,
                    'branch_id' => $branchId,
                    'action' => 'assigned',
                    'effective_from' => $employee->joining_date,
                    'changed_by' => auth()->id(),
                    'notes' => 'Initial branch assignment.',
                ]);
            }

            $employee->emergencyContacts()->createMany(
                $validated['emergency_contacts'] ?? []
            );

            // Audit log
            $this->audit->log(
                $employee,
                'created',
                null,
                [
                    'employee' => $employee->toArray(),

                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'status' => $user->status,
                    ],

                    'role_ids' => $validated['role_ids'],

                    'branch_ids' => $validated['branch_ids'],

                    'emergency_contacts' => $employee->emergencyContacts()
                        ->get()
                        ->toArray(),

                    'employment_history' => $employee->employmentHistories()
                        ->get()
                        ->toArray(),

                    'status_history' => $employee->statusHistories()
                        ->get()
                        ->toArray(),

                    'branch_history' => $employee->branchHistories()
                        ->get()
                        ->toArray(),
                ],
                'Employee, login account, roles, branches, emergency contacts and initial histories created.',
                [],
                auth()->user(),
                $companyId,
                null
            );

            return $employee->load([
                'user:id,name,email,status',
                'department',
                'designation',
                'user.branches:id,name,code',
                'user.roles:id,name,slug',
                'emergencyContacts',
                'employmentHistories',
                'statusHistories',
                'branchHistories.branch',
            ]);
        });

        return response()->json([
            'message' => 'Employee created successfully.',
            'data' => $employee,
        ], 201);
    }

    public function show($id)
    {
        $employee = Employee::where('company_id', $this->companyId())
            ->with([
                'user:id,name,email,status',
                'user.branches:id,name,code',
                'user.roles:id,name,slug',
                'department',
                'designation',
                'branchHistories.branch',
                'documents',
                'emergencyContacts',
                'employmentHistories',
                'statusHistories',
            ])
            ->findOrFail($id);

        return response()->json($employee);
    }

    public function update(Request $request, $id)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->with('user')
            ->findOrFail($id);

        $user = $employee->user;

        $validated = $request->validate([
            'email' => [
                'sometimes',
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'confirmed'],

            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:50'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'national_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'country' => ['sometimes', 'nullable', 'string', 'max:255'],
            'employment_status' => [
                'sometimes',
                'required',
                'string',
                Rule::in([
                    'active',
                    'inactive',
                    'on_leave',
                    'suspended',
                    'terminated',
                    'resigned',
                ]),
            ],
            'employment_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'notes' => ['sometimes', 'nullable', 'string'],

            'department_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('departments', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', true),
            ],
            'designation_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('designations', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', true),
            ],

            'role_ids' => ['sometimes', 'array', 'min:1'],
            'role_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('roles', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'branch_ids' => ['sometimes', 'array', 'min:1'],
            'branch_ids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('branches', 'id')
                    ->where('company_id', $companyId)
                    ->where('status', 'active'),
            ],

            'emergency_contacts' => [
                'sometimes',
                'array',
                function ($attribute, $value, $fail) {
                    $primaryCount = collect($value)
                        ->where('is_primary', true)
                        ->count();

                    if ($primaryCount > 1) {
                        $fail('Only one emergency contact can be primary.');
                    }
                },
            ],

            'emergency_contacts.*.id' => [
                'sometimes',
                'uuid',
                'distinct',
                Rule::exists('employee_emergency_contacts', 'id')
                    ->where('employee_id', $id),
            ],

            'emergency_contacts.*.name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['required', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:30'],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
            'emergency_contacts.*.address' => ['nullable', 'string'],
            'emergency_contacts.*.is_primary' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use (
            $employee,
            $user,
            $validated,
            $companyId
        ) {
            $oldValues = $employee->only([
                'department_id',
                'designation_id',
                'first_name',
                'last_name',
                'phone',
                'gender',
                'date_of_birth',
                'nationality',
                'national_id',
                'address',
                'city',
                'state',
                'postal_code',
                'country',
                'employment_type',
                'employment_status',
                'notes',
            ]);

            // Capture old related data for audit
            $oldAuditValues = [
                'employee' => $oldValues,

                'user' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status,
                ],

                'role_ids' => $user->roles()
                    ->pluck('roles.id')
                    ->all(),

                'branch_ids' => $user->branches()
                    ->pluck('branches.id')
                    ->all(),

                'emergency_contacts' => $employee->emergencyContacts()
                    ->get()
                    ->toArray(),

                'employment_history' => $employee->employmentHistories()
                    ->get()
                    ->toArray(),

                'branch_history' => $employee->branchHistories()
                    ->get()
                    ->toArray(),
            ];

            $employeeFields = [
                'department_id',
                'designation_id',
                'first_name',
                'last_name',
                'phone',
                'gender',
                'date_of_birth',
                'nationality',
                'national_id',
                'address',
                'city',
                'state',
                'postal_code',
                'country',
                'employment_type',
                'employment_status',
                'notes',
            ];

            $employeeData = collect($validated)
                ->only($employeeFields)
                ->toArray();

            if (!empty($employeeData)) {
                $employee->update($employeeData);
            }

            // Create status history when employment status changes
            if (
                array_key_exists('employment_status', $employeeData) &&
                $oldValues['employment_status'] !== $employee->employment_status
            ) {
                EmployeeStatusHistory::create([
                    'employee_id' => $employee->id,
                    'old_status' => $oldValues['employment_status'],
                    'new_status' => $employee->employment_status,
                    'effective_date' => now()->toDateString(),
                    'reason' => 'Employee employment status updated.',
                    'changed_by' => auth()->id(),
                ]);
            }

            // Create employment history when employment details change
            $employmentChanges = [];

            if (
                array_key_exists('department_id', $employeeData) &&
                $oldValues['department_id'] != $employee->department_id
            ) {
                $employmentChanges[] = 'department_change';
            }

            if (
                array_key_exists('designation_id', $employeeData) &&
                $oldValues['designation_id'] != $employee->designation_id
            ) {
                $employmentChanges[] = 'designation_change';
            }

            if (
                array_key_exists('employment_type', $employeeData) &&
                $oldValues['employment_type'] != $employee->employment_type
            ) {
                $employmentChanges[] = 'employment_type_change';
            }

            if (!empty($employmentChanges)) {

                $effectiveDate = now()->toDateString();

                // Close previous active employment history
                $previousHistoryId = $employee->employmentHistories()
                    ->whereNull('effective_until')
                    ->lockForUpdate()
                    ->orderByDesc('effective_from')
                    ->value('id');

                if ($previousHistoryId) {
                    $employee->employmentHistories()
                        ->where('id', $previousHistoryId)
                        ->update([
                            'effective_until' => $effectiveDate,
                        ]);
                }

                // Create new employment history
                EmployeeEmploymentHistory::create([
                    'employee_id' => $employee->id,
                    'department_id' => $employee->department_id,
                    'designation_id' => $employee->designation_id,
                    'employment_type' => $employee->employment_type,
                    'effective_from' => $effectiveDate,
                    'change_type' => count($employmentChanges) > 1
                        ? 'multiple_changes'
                        : $employmentChanges[0],
                    'reason' => 'Employee employment details updated.',
                    'changed_by' => auth()->id(),
                ]);
            }

            // Update login account
            $userData = [];

            if (array_key_exists('employment_status', $employeeData)) {
                $userData['status'] = in_array(
                    $employee->employment_status,
                    ['terminated', 'resigned', 'suspended'],
                    true
                ) ? 'inactive' : 'active';
            }

            if (array_key_exists('email', $validated)) {
                $userData['email'] = $validated['email'];
            }

            if (!empty($validated['password'])) {
                $userData['password'] = $validated['password'];
            }

            if (
                array_key_exists('first_name', $validated) ||
                array_key_exists('last_name', $validated)
            ) {
                $userData['name'] = trim(
                    $employee->first_name . ' ' . ($employee->last_name ?? '')
                );
            }

            if (!empty($userData)) {
                $user->update($userData);
            }

            // Update roles
            if (array_key_exists('role_ids', $validated)) {
                $user->roles()->sync($validated['role_ids']);
            }

            // Update branch assignments and history
            if (array_key_exists('branch_ids', $validated)) {

                $oldBranchIds = $user->branches()
                    ->pluck('branches.id')
                    ->all();

                $newBranchIds = $validated['branch_ids'];

                $addedBranchIds = array_diff($newBranchIds, $oldBranchIds);
                $removedBranchIds = array_diff($oldBranchIds, $newBranchIds);

                $effectiveDate = now()->toDateString();

                // Sync user branch assignments
                $user->branches()->sync($newBranchIds);

                // Record newly assigned branches
                foreach ($addedBranchIds as $branchId) {
                    EmployeeBranchHistory::create([
                        'employee_id' => $employee->id,
                        'branch_id' => $branchId,
                        'action' => 'assigned',
                        'effective_from' => $effectiveDate,
                        'changed_by' => auth()->id(),
                        'notes' => 'Branch assigned to employee.',
                    ]);
                }

                // Close previous assignment and record removal
                foreach ($removedBranchIds as $branchId) {

                    EmployeeBranchHistory::where('employee_id', $employee->id)
                        ->where('branch_id', $branchId)
                        ->where('action', 'assigned')
                        ->whereNull('effective_until')
                        ->orderByDesc('effective_from')
                        ->first()
                        ?->update([
                            'effective_until' => $effectiveDate,
                        ]);

                    EmployeeBranchHistory::create([
                        'employee_id' => $employee->id,
                        'branch_id' => $branchId,
                        'action' => 'removed',
                        'effective_from' => $effectiveDate,
                        'changed_by' => auth()->id(),
                        'notes' => 'Branch removed from employee.',
                    ]);
                }
            }

            // Update emergency contacts
            if (array_key_exists('emergency_contacts', $validated)) {

                $keptContactIds = [];

                foreach ($validated['emergency_contacts'] as $contactData) {

                    $contactId = $contactData['id'] ?? null;

                    unset($contactData['id']);

                    // Unchecked checkbox ko false treat karein
                    $contactData['is_primary'] = $contactData['is_primary'] ?? false;

                    if ($contactId) {

                        $employee->emergencyContacts()
                            ->where('id', $contactId)
                            ->update($contactData);

                        $keptContactIds[] = $contactId;

                    } else {

                        $newContact = $employee->emergencyContacts()
                            ->create($contactData);

                        $keptContactIds[] = $newContact->id;
                    }
                }

                // Remove contacts omitted from the submitted list
                $employee->emergencyContacts()
                    ->whereNotIn('id', $keptContactIds)
                    ->delete();
            }

            // Capture updated employee data
            $employee->refresh();

            $freshUser = $user->fresh();

            $newValues = [
                'employee' => $employee->only($employeeFields),

                'user' => [
                    'name' => $freshUser->name,
                    'email' => $freshUser->email,
                    'status' => $freshUser->status,
                ],

                'role_ids' => $user->roles()
                    ->pluck('roles.id')
                    ->all(),

                'branch_ids' => $user->branches()
                    ->pluck('branches.id')
                    ->all(),

                'emergency_contacts' => $employee->emergencyContacts()
                    ->get()
                    ->toArray(),

                'employment_history' => $employee->employmentHistories()
                    ->get()
                    ->toArray(),

                'branch_history' => $employee->branchHistories()
                    ->get()
                    ->toArray(),
            ];

            // Audit log
            $this->audit->log(
                $employee,
                'updated',
                $oldAuditValues,
                $newValues,
                'Employee information, account, roles, branches and emergency contacts updated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Employee updated successfully.',
            'data' => $employee->fresh()->load([
                'user:id,name,email,status',
                'department',
                'designation',
                'user.branches:id,name,code',
                'user.roles:id,name,slug',
                'emergencyContacts',
                'employmentHistories',
                'statusHistories',
                'branchHistories.branch',
            ]),
        ]);
    }

    
    public function activate($id)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->where('employment_status', 'inactive')
            ->with('user')
            ->findOrFail($id);

        DB::transaction(function () use ($employee, $companyId) {

            $oldValues = [
                'employment_status' => $employee->employment_status,
                'user_status' => $employee->user->status,
            ];

            $employee->update([
                'employment_status' => 'active',
            ]);

            $employee->user->update([
                'status' => 'active',
            ]);

            EmployeeStatusHistory::create([
                'employee_id' => $employee->id,
                'old_status' => $oldValues['employment_status'],
                'new_status' => 'active',
                'effective_date' => now()->toDateString(),
                'reason' => 'Employee activated.',
                'changed_by' => auth()->id(),
            ]);

            $newValues = [
                'employment_status' => $employee->fresh()->employment_status,
                'user_status' => $employee->user->fresh()->status,
            ];

            $this->audit->log(
                $employee,
                'activated',
                $oldValues,
                $newValues,
                'Employee activated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Employee activated successfully.',
        ]);
    }

    public function deactivate($id)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->where('employment_status', 'active')
            ->with('user')
            ->findOrFail($id);

        DB::transaction(function () use ($employee, $companyId) {

            $oldValues = [
                'employment_status' => $employee->employment_status,
                'user_status' => $employee->user->status,
            ];

            $employee->update([
                'employment_status' => 'inactive',
            ]);

            $employee->user->update([
                'status' => 'active',
            ]);

            EmployeeStatusHistory::create([
                'employee_id' => $employee->id,
                'old_status' => $oldValues['employment_status'],
                'new_status' => 'inactive',
                'effective_date' => now()->toDateString(),
                'reason' => 'Employee deactivated.',
                'changed_by' => auth()->id(),
            ]);

            $newValues = [
                'employment_status' => $employee->fresh()->employment_status,
                'user_status' => $employee->user->fresh()->status,
            ];

            $this->audit->log(
                $employee,
                'deactivated',
                $oldValues,
                $newValues,
                'Employee deactivated.',
                [],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Employee deactivated successfully.',
        ]);
    }
}
