<?php

use App\Http\Controllers\Api\Platform\Company\CompanyController;
use Illuminate\Support\Facades\Route;

Route::middleware('platform.admin')->prefix('platform')->group(function () {
    Route::get('/companies', [CompanyController::class, 'index']);
    Route::post('/companies', [CompanyController::class, 'store']);
    Route::get('/companies/{company}', [CompanyController::class, 'show']);
    Route::put('/companies/{company}/modules', [CompanyController::class, 'updateModules']);
});
