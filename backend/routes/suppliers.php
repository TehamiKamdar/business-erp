<?php

use App\Http\Controllers\Api\Suppliers\SupplierAddressController;
use App\Http\Controllers\Api\Suppliers\SupplierController;
use App\Http\Controllers\Api\Suppliers\SupplierInvoiceController;
use App\Http\Controllers\Api\Suppliers\SupplierLedgerController;
use App\Http\Controllers\Api\Suppliers\SupplierPaymentController;
use Illuminate\Support\Facades\Route;

Route::prefix('suppliers')->group(function () {
    Route::get('/', [SupplierController::class, 'index'])
        ->middleware('permission:suppliers.view');

    Route::post('/', [SupplierController::class, 'store'])
        ->middleware('permission:suppliers.create');

    Route::get('/{id}', [SupplierController::class, 'show'])
        ->middleware('permission:suppliers.view');

    Route::put('/{id}', [SupplierController::class, 'update'])
        ->middleware('permission:suppliers.edit');

    Route::patch('/{id}', [SupplierController::class, 'update'])
        ->middleware('permission:suppliers.edit');

    Route::delete('/{id}', [SupplierController::class, 'destroy'])
        ->middleware('permission:suppliers.archive');

    Route::patch('/{id}/activate', [SupplierController::class, 'activate'])
        ->middleware('permission:suppliers.activate');

    Route::patch('/{id}/deactivate', [SupplierController::class, 'deactivate'])
        ->middleware('permission:suppliers.deactivate');

        // Supplier Addresses
        Route::prefix('{supplierId}/addresses')->group(function () {

            Route::get('/', [SupplierAddressController::class, 'index'])
                ->middleware('permission:suppliers.view');

            Route::post('/', [SupplierAddressController::class, 'store'])
                ->middleware('permission:suppliers.edit');

            Route::get('/{id}', [SupplierAddressController::class, 'show'])
                ->middleware('permission:suppliers.view');

            Route::put('/{id}', [SupplierAddressController::class, 'update'])
                ->middleware('permission:suppliers.edit');

            Route::patch('/{id}', [SupplierAddressController::class, 'update'])
                ->middleware('permission:suppliers.edit');

            Route::delete('/{id}', [SupplierAddressController::class, 'destroy'])
                ->middleware('permission:suppliers.edit');
        });
});

Route::middleware('active.branch')->group(function () {
    
    Route::prefix('supplier-invoices')->group(function () {
        Route::get('/', [SupplierInvoiceController::class, 'index'])
            ->middleware('permission:supplier_invoices.view');

        Route::post('/', [SupplierInvoiceController::class, 'store'])
            ->middleware('permission:supplier_invoices.create');

        Route::get('/{id}', [SupplierInvoiceController::class, 'show'])
            ->middleware('permission:supplier_invoices.view');

        Route::post('/{id}/items', [SupplierInvoiceController::class, 'addItem'])  
            ->middleware('permission:supplier_invoices.edit');

        Route::delete('/{id}/items/{itemId}', [SupplierInvoiceController::class, 'removeItem'])
            ->middleware('permission:supplier_invoices.edit');

        Route::put('/{id}/items/{itemId}', [SupplierInvoiceController::class, 'updateItem'])
            ->middleware('permission:supplier_invoices.edit');

        Route::put('/{id}', [SupplierInvoiceController::class, 'update'])
            ->middleware('permission:supplier_invoices.edit');

        Route::post('/{id}/post', [SupplierInvoiceController::class, 'post'])
            ->middleware('permission:supplier_invoices.post');

        Route::post('/{id}/cancel', [SupplierInvoiceController::class, 'cancel'])
            ->middleware('permission:supplier_invoices.cancel');

        Route::get('/{id}/print', [SupplierInvoiceController::class, 'print'])
            ->middleware('permission:supplier_invoices.print');
    });

    Route::prefix('supplier-payments')
    ->group(function () {
        Route::get('/', [SupplierPaymentController::class, 'index'])
            ->middleware('permission:supplier_payments.view');

        Route::post('/', [SupplierPaymentController::class, 'store'])
            ->middleware('permission:supplier_payments.create');

        Route::get('/{id}', [SupplierPaymentController::class, 'show'])
            ->middleware('permission:supplier_payments.view');

        Route::post('/{id}/post', [SupplierPaymentController::class, 'post'])
            ->middleware('permission:supplier_payments.post');
    });

    Route::get('/suppliers/{id}/ledger', [SupplierLedgerController::class, 'index'])
        ->middleware('permission:supplier_ledgers.view');
});