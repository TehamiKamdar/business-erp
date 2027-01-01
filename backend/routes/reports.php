<?php

use App\Http\Controllers\Api\Reports\CustomerReportsController;
use App\Http\Controllers\Api\Reports\StockReportsController;
use Illuminate\Support\Facades\Route;

Route::middleware('active.branch')->group(function() {
    Route::prefix('reports')->group(function() {
        Route::prefix('customers')->group(function() {
            Route::get('/outstanding-summary', [CustomerReportsController::class, 'outstandingSummary'])
                ->middleware('permission:customer_reports.view');

            Route::get('/aging', [CustomerReportsController::class, 'agingReport'])
                ->middleware('permission:customer_reports.view');

            Route::get('/sales-summary', [CustomerReportsController::class, 'salesSummary'])
                ->middleware('permission:customer_reports.view');

            Route::get('/payment-history', [CustomerReportsController::class, 'paymentHistory'])
                ->middleware('permission:customer_reports.view');

            Route::get('/top-customers', [CustomerReportsController::class, 'topCustomers'])
                ->middleware('permission:customer_reports.view');
        });

        Route::prefix('stock')->group(function() {
            Route::get('/on-hand', [StockReportsController::class, 'onHand'])
                ->middleware('permission:reports.stock');
        });

    });
});