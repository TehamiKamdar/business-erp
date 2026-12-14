<?php

namespace App\Http\Controllers\Api\Accounting;

use App\Http\Controllers\Controller;
use App\Models\CashBankAccount;
use App\Models\ChartOfAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CashBankAccountController extends Controller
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

    private function branchIds()
    {
        return auth()->user()
            ->branches()
            ->pluck('branches.id');
    }

    public function index(Request $request)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $accounts = CashBankAccount::query()
            ->with(['branch', 'chartOfAccount'])
            ->where('company_id', $companyId)
            ->where(function ($query) use ($branchIds) {
                $query->whereNull('branch_id')
                    ->orWhereIn('branch_id', $branchIds);
            })
            ->when($request->filled('branch_id'), function ($query) use ($request, $branchIds) {
                $branchId = $request->branch_id;

                abort_unless(
                    $branchIds->contains($branchId),
                    403,
                    'Unauthorized branch access.'
                );

                $query->where('branch_id', $branchId);
            })
            ->when($request->filled('account_type'), function ($query) use ($request) {
                $query->where('account_type', $request->account_type);
            })
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->boolean('status'));
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->search;

                $query->where(function ($q) use ($search) {
                    $q->where('account_name', 'like', "%{$search}%")
                        ->orWhere('bank_name', 'like', "%{$search}%")
                        ->orWhere('account_number', 'like', "%{$search}%")
                        ->orWhere('account_title', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate(15);

        return response()->json($accounts);
    }

    public function store(Request $request)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid', 'exists:branches,id'],
            'account_name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(['cash', 'bank'])],
            'chart_of_account_id' => [
                'required',
                'uuid',
                'exists:chart_of_accounts,id',
            ],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'account_title' => ['nullable', 'string', 'max:255'],
            'iban' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],
        ]);

        if (
            !empty($validated['branch_id']) &&
            !$branchIds->contains($validated['branch_id'])
        ) {
            abort(403, 'Unauthorized branch access.');
        }

        $expectedAccountCode = $validated['account_type'] === 'cash'
            ? '1112'
            : '1113';

        $chartOfAccount = ChartOfAccount::query()
            ->where('id', $validated['chart_of_account_id'])
            ->where('company_id', $companyId)
            ->where('account_code', $expectedAccountCode)
            ->where('account_type', 'asset')
            ->where('account_subtype', 'current_asset')
            ->where('normal_balance', 'debit')
            ->where('is_control_account', false)
            ->where('status', true)
            ->first();

        if (!$chartOfAccount) {
            return response()->json([
                'message' => "Selected GL account is invalid for this {$validated['account_type']} account.",
            ], 422);
        }

        $account = DB::transaction(function () use (
            $validated,
            $companyId
        ) {
            return CashBankAccount::create([
                'company_id' => $companyId,
                'branch_id' => $validated['branch_id'] ?? null,
                'chart_of_account_id' => $validated['chart_of_account_id'],
                'account_name' => $validated['account_name'],
                'account_type' => $validated['account_type'],
                'bank_name' => $validated['bank_name'] ?? null,
                'account_number' => $validated['account_number'] ?? null,
                'account_title' => $validated['account_title'] ?? null,
                'iban' => $validated['iban'] ?? null,
                'currency' => strtoupper($validated['currency']),
                'opening_balance' => 0,
                'current_balance' => 0,
                'is_default' => false,
                'status' => true,
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        return response()->json([
            'message' => 'Cash/Bank account created successfully.',
            'data' => $account->load(['branch', 'chartOfAccount']),
        ], 201);
    }

    public function show(string $accountId)
    {
        $companyId = $this->companyId();
        $branchIds = $this->branchIds();

        $account = CashBankAccount::query()
            ->with(['branch', 'chartOfAccount'])
            ->where('company_id', $companyId)
            ->where(function ($query) use ($branchIds) {
                $query->whereNull('branch_id')
                    ->orWhereIn('branch_id', $branchIds);
            })
            ->where('id', $accountId)
            ->firstOrFail();

        return response()->json([
            'data' => $account,
        ]);
    }
}