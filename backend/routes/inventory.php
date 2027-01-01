<?php

use App\Http\Controllers\Api\Inventory\StockAdjustmentController;
use App\Http\Controllers\Api\Inventory\StockTransferController;
use App\Http\Controllers\Api\Inventory\WarehouseController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Inventory\OpeningStockController;

Route::middleware('active.branch')->group(function () {
    Route::prefix('stock-adjustments')->name('stock-adjustments.')->group(function () {

        Route::get('/', [StockAdjustmentController::class, 'index'])
            ->middleware('permission:stock_adjustments.view');

        Route::post('/', [StockAdjustmentController::class, 'store'])
            ->middleware('permission:stock_adjustments.create');

        Route::get('/{id}', [StockAdjustmentController::class, 'show'])
            ->middleware('permission:stock_adjustments.view');

        Route::put('/{id}', [StockAdjustmentController::class, 'update'])
            ->middleware('permission:stock_adjustments.edit');

        Route::patch('/{id}', [StockAdjustmentController::class, 'update'])
            ->middleware('permission:stock_adjustments.edit');

        Route::post('/{id}/approve', [StockAdjustmentController::class, 'approve'])
            ->middleware('permission:stock_adjustments.approve');

        Route::post('/{id}/post', [StockAdjustmentController::class, 'post'])
            ->middleware('permission:stock_adjustments.approve');

        Route::post('/{id}/cancel', [StockAdjustmentController::class, 'cancel'])
            ->middleware('permission:stock_adjustments.edit');

    });

    Route::prefix('stock-transfers')->name('stock-transfers.')->group(function () {

        Route::get('/', [StockTransferController::class, 'index'])
            ->middleware('permission:stock_transfers.view');

        Route::post('/', [StockTransferController::class, 'store'])
            ->middleware('permission:stock_transfers.create');

        Route::post('/{id}/dispatch', [StockTransferController::class, 'dispatch'])
            ->middleware('permission:stock_transfers.edit');

        Route::post('/{id}/receive', [StockTransferController::class, 'receive'])
            ->middleware('permission:stock_transfers.receive');

        Route::post('/{id}/cancel', [StockTransferController::class, 'cancel'])
            ->middleware('permission:stock_transfers.cancel');

        Route::get('/{id}', [StockTransferController::class, 'show'])
            ->middleware('permission:stock_transfers.view');
    });

    Route::prefix('warehouses')->name('warehouses.')->group(function () {
        Route::get('/', [WarehouseController::class, 'index'])
            ->middleware('permission:warehouses.view');

        Route::post('/', [WarehouseController::class, 'store'])
            ->middleware('permission:warehouses.create');

        Route::get('/{id}', [WarehouseController::class, 'show'])
            ->middleware('permission:warehouses.view');

        Route::put('/{id}', [WarehouseController::class, 'update'])
            ->middleware('permission:warehouses.edit');

        Route::patch('/{id}', [WarehouseController::class, 'update'])
            ->middleware('permission:warehouses.edit');

        Route::delete('/{id}', [WarehouseController::class, 'destroy'])
            ->middleware('permission:warehouses.deactivate');
    });


    Route::prefix('opening-stocks')->group(function () {
        Route::get('/', [OpeningStockController::class, 'index'])
            ->middleware('permission:opening_stocks.view');

        Route::post('/', [OpeningStockController::class, 'store'])
            ->middleware('permission:opening_stocks.create');
    });

});