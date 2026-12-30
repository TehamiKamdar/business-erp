<?php

use App\Http\Controllers\Api\Sales\CustomerPaymentController;
use App\Http\Controllers\Api\Sales\CustomerPriceController;
use App\Http\Controllers\Api\Sales\CustomerRefundController;
use App\Http\Controllers\Api\Sales\SalesInvoiceController;
use App\Http\Controllers\Api\Sales\SalesOrderController;
use App\Http\Controllers\Api\Sales\SalesReturnController;
use Illuminate\Support\Facades\Route;

Route::prefix('customer-prices')->group(function () {

    Route::get('/', [CustomerPriceController::class, 'index'])
        ->middleware('permission:customer_prices.view');

    Route::post('/', [CustomerPriceController::class, 'store'])
        ->middleware('permission:customer_prices.create');

    Route::get('/{priceId}', [CustomerPriceController::class, 'show'])
        ->middleware('permission:customer_prices.view');

    Route::put('/{priceId}', [CustomerPriceController::class, 'update'])
        ->middleware('permission:customer_prices.edit');

    Route::delete('/{priceId}', [CustomerPriceController::class, 'destroy'])
        ->middleware('permission:customer_prices.edit');

});

Route::middleware('active.branch')->group(function () {
    
    Route::prefix('sales-orders')->group(function () {
        Route::get('/', [SalesOrderController::class, 'index'])
            ->middleware('permission:sales_orders.view');

        Route::post('/', [SalesOrderController::class, 'store'])
            ->middleware('permission:sales_orders.create');

        Route::get('/{salesOrderId}', [SalesOrderController::class, 'show'])
            ->middleware('permission:sales_orders.view');

        Route::post('/{salesOrderId}/approve', [SalesOrderController::class, 'approve'])
            ->middleware('permission:sales_orders.approve');

        Route::post('/{salesOrderId}/reject', [SalesOrderController::class, 'reject'])
            ->middleware('permission:sales_orders.reject');

        Route::post('/{salesOrderId}/cancel', [SalesOrderController::class, 'cancel'])
            ->middleware('permission:sales_orders.cancel');
    });

    Route::prefix('sales-invoices')->group(function () {
        Route::get('/', [SalesInvoiceController::class, 'index'])
            ->middleware('permission:sales_invoices.view');

        Route::post('/', [SalesInvoiceController::class, 'store'])
            ->middleware('permission:sales_invoices.create');

        Route::get('/{id}', [SalesInvoiceController::class, 'show'])
            ->middleware('permission:sales_invoices.view');

            // This route to test later
        Route::put('/{id}', [SalesInvoiceController::class, 'update'])
            ->middleware('permission:sales_invoices.edit');

        Route::post('/{id}/approve', [SalesInvoiceController::class, 'approve'])
            ->middleware('permission:sales_invoices.approve');

        Route::post('/{id}/cancel', [SalesInvoiceController::class, 'cancel'])
            ->middleware('permission:sales_invoices.cancel');
    });

    Route::prefix('sales-returns')->group(function () {
        Route::get('/', [SalesReturnController::class, 'index'])
            ->middleware('permission:sales_returns.view');

        Route::post('/', [SalesReturnController::class, 'store'])
            ->middleware('permission:sales_returns.create');

        Route::get('/{id}', [SalesReturnController::class, 'show'])
            ->middleware('permission:sales_returns.view');

            // This route to test later
        Route::put('/{id}', [SalesReturnController::class, 'update'])
            ->middleware('permission:sales_returns.edit');

        Route::post('/{id}/approve', [SalesReturnController::class, 'approve'])
            ->middleware('permission:sales_returns.approve');

        Route::post('/{id}/post', [SalesReturnController::class, 'post'])
            ->middleware('permission:sales_returns.post');

        Route::post('/{id}/cancel', [SalesReturnController::class, 'cancel'])
            ->middleware('permission:sales_returns.cancel');
    });

    Route::prefix('customer-payments')->group(function () {
        Route::get('/', [CustomerPaymentController::class, 'index'])
            ->middleware('permission:customer_payments.view');

        Route::post('/', [CustomerPaymentController::class, 'store'])
            ->middleware('permission:customer_payments.create');

        Route::get('/{paymentId}', [CustomerPaymentController::class, 'show'])
            ->middleware('permission:customer_payments.view');

        Route::put('/{paymentId}', [CustomerPaymentController::class, 'update'])
            ->middleware('permission:customer_payments.edit');

        Route::post('/{paymentId}/post', [CustomerPaymentController::class, 'post'])
            ->middleware('permission:customer_payments.approve');

        Route::post('/{paymentId}/cancel', [CustomerPaymentController::class, 'cancel'])
            ->middleware('permission:customer_payments.cancel');
    });

    Route::prefix('customer-refunds')->group(function () {
        Route::get('/', [CustomerRefundController::class, 'index'])
            ->middleware('permission:customer_refunds.view');

        Route::post('/', [CustomerRefundController::class, 'store'])
            ->middleware('permission:customer_refunds.create');

        Route::get('/{id}', [CustomerRefundController::class, 'show'])
            ->middleware('permission:customer_refunds.view');

        Route::post('/{id}/post', [CustomerRefundController::class, 'post'])
            ->middleware('permission:customer_refunds.post');

        Route::post('/{id}/cancel', [CustomerRefundController::class, 'cancel'])
            ->middleware('permission:customer_refunds.cancel');
    });
});