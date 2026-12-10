<?php

namespace App\Http\Controllers\Api\Suppliers;

use App\Http\Controllers\Controller;
use App\Models\CashBankAccount;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierPaymentController extends Controller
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
        $branchIds = $this->branchIds();

        $query = SupplierPayment::with([
            'supplier',
            'branch',
            'cashBankAccount',
            'paymentMethod',
            'creator',
        ])
            ->whereIn('branch_id', $branchIds);

        if ($request->filled('branch_id')) {
            abort_unless(
                $branchIds->contains($request->branch_id),
                403,
                'Unauthorized branch access.'
            );

            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('payment_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('payment_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', "%{$search}%")
                    ->orWhere('reference_number', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($supplierQuery) use ($search) {
                        $supplierQuery->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $payments = $query
            ->latest('payment_date')
            ->latest('created_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'success' => true,
            'data' => $payments,
        ]);
    }

    public function show(string $id)
    {
        $branchIds = $this->branchIds();

        $payment = SupplierPayment::with([
            'supplier',
            'branch',
            'cashBankAccount',
            'paymentMethod',
            'creator',
            'allocations.supplierInvoice',
            'tradeIns.product',
            'tradeIns.warehouse',
            'tradeIns.unit',
            'cashBankTransactions',
        ])
            ->whereIn('branch_id', $branchIds)
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $payment,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'uuid', 'exists:suppliers,id'],
            'branch_id' => ['required', 'uuid', 'exists:branches,id'],
            'cash_bank_account_id' => ['nullable', 'uuid', 'exists:cash_bank_accounts,id'],
            'payment_method_id' => ['nullable', 'uuid', 'exists:payment_methods,id'],
            'payment_number' => ['required', 'string', 'max:255'],
            'payment_date' => ['required', 'date'],
            'cash_amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            // Supplier Payment Allocations
            'allocations' => ['nullable', 'array', 'min:1'],
            'allocations.*.supplier_invoice_id' => [
                'required',
                'uuid',
                'distinct',
                'exists:supplier_invoices,id',
            ],
            'allocations.*.allocated_amount' => [
                'required',
                'numeric',
                'gt:0',
            ],
            // Supplier Payment Trade-Ins
            'trade_ins' => ['nullable', 'array', 'min:1'],

            'trade_ins.*.item_type' => [
                'required',
                'in:stock,asset',
            ],

            'trade_ins.*.product_id' => [
                'nullable',
                'uuid',
                'exists:products,id',
            ],

            'trade_ins.*.warehouse_id' => [
                'nullable',
                'uuid',
                'exists:warehouses,id',
            ],

            'trade_ins.*.unit_id' => [
                'nullable',
                'uuid',
                'exists:units,id',
            ],

            'trade_ins.*.description' => [
                'nullable',
                'string',
                'max:255',
            ],

            'trade_ins.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
            ],

            'trade_ins.*.agreed_unit_value' => [
                'required',
                'numeric',
                'min:0',
            ],

            'trade_ins.*.notes' => [
                'nullable',
                'string',
            ],
        ]);

        $companyId = $this->companyId();

        abort_unless(
            $this->branchIds()->contains($validated['branch_id']),
            403,
            'Unauthorized branch access.'
        );

        $supplier = Supplier::where('id', $validated['supplier_id'])
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->firstOrFail();

        $cashAmount = round((float) $validated['cash_amount'], 2);

        if ($cashAmount > 0) {
            $cashBankAccount = CashBankAccount::where(
                'id',
                $validated['cash_bank_account_id'] ?? null
            )
                ->where('company_id', $companyId)
                ->where('branch_id', $validated['branch_id'])
                ->where('status', 'active')
                ->first();

            if (!$cashBankAccount) {
                return response()->json([
                    'success' => false,
                    'message' => 'A valid active cash/bank account is required.',
                ], 422);
            }

            if (empty($validated['payment_method_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment method is required for cash/bank payment.',
                ], 422);
            }
        }

        $payment = DB::transaction(function () use (
            $validated,
            $supplier,
            $cashAmount
        ) {
            $allocations = $validated['allocations'] ?? [];

            $totalAllocated = round(
                collect($allocations)->sum('allocated_amount'),
                2
            );

            if ($totalAllocated > $cashAmount) {
                abort(422, 'Allocated amount cannot exceed cash payment amount.');
            }

            $payment = SupplierPayment::create([
                'supplier_id' => $supplier->id,
                'branch_id' => $validated['branch_id'],
                'cash_bank_account_id' => $validated['cash_bank_account_id'] ?? null,
                'payment_method_id' => $validated['payment_method_id'] ?? null,
                'payment_number' => $validated['payment_number'],
                'payment_date' => $validated['payment_date'],
                'cash_amount' => $cashAmount,
                'trade_in_amount' => 0,
                'total_amount' => $cashAmount,
                'currency' => $validated['currency'] ?? 'PKR',
                'reference_number' => $validated['reference_number'] ?? null,
                'status' => 'draft',
                'notes' => $validated['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($allocations as $allocation) {
                $invoice = SupplierInvoice::where(
                    'id',
                    $allocation['supplier_invoice_id']
                )
                    ->where('supplier_id', $supplier->id)
                    ->whereIn('branch_id', $this->branchIds())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!in_array($invoice->status, ['posted', 'partially_paid'])) {
                    abort(422, 'Only posted or partially paid invoices can receive payments.');
                }

                $reservedAmount = SupplierPaymentAllocation::where(
                    'supplier_invoice_id',
                    $invoice->id
                )
                    ->whereHas('supplierPayment', function ($query) {
                        $query->where('status', 'draft');
                    })
                    ->sum('allocated_amount');

                $availableBalance = round(
                    (float) $invoice->balance_amount - (float) $reservedAmount,
                    2
                );

                $allocatedAmount = round(
                    (float) $allocation['allocated_amount'],
                    2
                );

                if ($allocatedAmount > $availableBalance) {
                    abort(
                        422,
                        "Allocation exceeds available balance for invoice {$invoice->invoice_number}."
                    );
                }

                SupplierPaymentAllocation::create([
                    'supplier_payment_id' => $payment->id,
                    'supplier_invoice_id' => $invoice->id,
                    'allocated_amount' => $allocatedAmount,
                ]);
            }

            return $payment;
        });

        return response()->json([
            'success' => true,
            'message' => 'Supplier payment draft created successfully.',
            'data' => $payment->load([
                'supplier',
                'branch',
                'cashBankAccount',
                'paymentMethod',
            ]),
        ], 201);
    }
}
