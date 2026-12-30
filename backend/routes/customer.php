<?php

use App\Http\Controllers\Api\Customer\CustomerController;
use Illuminate\Support\Facades\Route;

Route::middleware('active.branch')->group( function() {
    Route::prefix('customers')->group( function() {
        
        Route::get('/', [CustomerController::class, 'index'])
            ->middleware('permission:customers.view');

        Route::post('/', [CustomerController::class, 'store'])
            ->middleware('permission:customers.create');

        Route::get('/{id}', [CustomerController::class, 'show'])
            ->middleware('permission:customers.view');

        Route::put('/{id}', [CustomerController::class, 'update'])
            ->middleware('permission:customers.edit');

        Route::delete('/{id}', [CustomerController::class, 'destroy'])
            ->middleware('permission:customers.deactivate');
    });
});