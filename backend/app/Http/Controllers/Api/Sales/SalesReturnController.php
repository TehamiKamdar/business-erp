<?php

namespace App\Http\Controllers\Api\Sales;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Accounting\JournalEntryService;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesReturnController extends Controller
{
    public function __construct(
        protected AuditService $auditService,
        protected JournalEntryService $journalEntryService
    ) {}

    private function currentBranch(Request $request)
    {
        return $request->attributes->get('currentBranch')
            ?? abort(403, 'Active branch context is missing.');
    }

public function index(Request $request)
{
    $branch = $this->currentBranch($request);

    $query = SalesReturn::query()
        ->where('branch_id', $branch->id)
        ->with([
            'customer',
            'branch',
            'warehouse',
            'salesInvoice',
            'creator',
            'approver',
            'items.product',
            'items.unit',
            'items.salesInvoiceItem',
        ]);

    $query->when($request->status, function ($q, $status) {
        $q->where('status', $status);
    });

    $query->when($request->customer_id, function ($q, $customerId) {
        $q->where('customer_id', $customerId);
    });

    $query->when($request->warehouse_id, function ($q, $warehouseId) {
        $q->where('warehouse_id', $warehouseId);
    });

    $query->when($request->from_date, function ($q, $date) {
        $q->whereDate('return_date', '>=', $date);
    });

    $query->when($request->to_date, function ($q, $date) {
        $q->whereDate('return_date', '<=', $date);
    });

    $query->when($request->search, function ($q, $search) {
        $q->where(function ($subQuery) use ($search) {
            $subQuery->where('return_number', 'like', "%{$search}%")
                ->orWhereHas('salesInvoice', function ($invoiceQuery) use ($search) {
                    $invoiceQuery->where('invoice_number', 'like', "%{$search}%");
                })
                ->orWhereHas('customer', function ($customerQuery) use ($search) {
                    $customerQuery->where('name', 'like', "%{$search}%");
                });
        });
    });

    $salesReturns = $query
        ->latest()
        ->paginate(15)
        ->withQueryString();

    return response()->json($salesReturns);
}
}