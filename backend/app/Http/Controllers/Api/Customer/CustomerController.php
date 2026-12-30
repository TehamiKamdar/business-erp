<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function __construct(
        protected AuditService $auditService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

    private function generateCustomerCode(string $companyId): string
    {
        $year = now()->format('Y');
        $prefix = "CUS-{$year}-";

        $lastCode = Customer::query()
            ->where('company_id', $companyId)
            ->where('customer_code', 'like', $prefix . '%')
            ->orderByDesc('customer_code')
            ->value('customer_code');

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
        $branch = $this->currentBranch($request);

        $customers = Customer::query()
            ->where('company_id', $branch->company_id)
            ->with('addresses')
            ->latest()
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $customers,
        ]);
    }

    public function store(Request $request)
    {
        $branch = $this->currentBranch($request);
        $companyId = $branch->company_id;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:255'],
            'opening_balance' => ['nullable', 'numeric'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'notes' => ['nullable', 'string'],
        ]);

        DB::table('companies')
            ->where('id', $companyId)
            ->lockForUpdate()
            ->first();

        $customerCode = $this->generateCustomerCode($companyId);

        $customer = Customer::create([
            ...$validated,
            'customer_code' => $customerCode,
            'company_id' => $companyId,
            'opening_balance' => $validated['opening_balance'] ?? 0,
            'payment_terms_days' => $validated['payment_terms_days'] ?? 0,
            'status' => $validated['status'] ?? 'active',
        ]);

        $this->auditService->log(
            auditable: $customer,
            action: 'created',
            newValues: $customer->toArray(),
            description: 'Customer created: ' . $customer->name,
            actor: Auth::user(),
            companyId: $companyId
        );

        return response()->json([
            'success' => true,
            'message' => 'Customer created successfully.',
            'data' => $customer,
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $customer = Customer::query()
            ->where('company_id', $branch->company_id)
            ->with('addresses')
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $customer,
        ]);
    }

    public function update(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $customer = Customer::query()
            ->where('company_id', $branch->company_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tax_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $oldValues = $customer->only(array_keys($validated));

        $customer->update($validated);

        $this->auditService->log(
            auditable: $customer,
            action: 'updated',
            oldValues: $oldValues,
            newValues: $customer->only(array_keys($validated)),
            description: 'Customer updated: ' . $customer->name,
            actor: Auth::user(),
            companyId: $branch->company_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Customer updated successfully.',
            'data' => $customer->fresh()->load('addresses'),
        ]);
    }

    public function destroy(Request $request, string $id)
    {
        $branch = $this->currentBranch($request);

        $customer = Customer::query()
            ->where('company_id', $branch->company_id)
            ->findOrFail($id);

        if ($customer->status === 'inactive') {
            return response()->json([
                'success' => false,
                'message' => 'Customer is already inactive.',
            ], 422);
        }

        $oldValues = ['status' => $customer->status];

        $customer->update([
            'status' => 'inactive',
        ]);

        $this->auditService->log(
            auditable: $customer,
            action: 'deactivated',
            oldValues: $oldValues,
            newValues: ['status' => 'inactive'],
            description: 'Customer deactivated: ' . $customer->name,
            actor: Auth::user(),
            companyId: $branch->company_id
        );

        return response()->json([
            'success' => true,
            'message' => 'Customer deactivated successfully.',
            'data' => $customer,
        ]);
    }
}
