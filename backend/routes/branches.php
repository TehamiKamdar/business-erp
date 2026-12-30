<?php

use App\Http\Controllers\Api\Company\BranchController;
use Illuminate\Support\Facades\Route;

Route::prefix('branches')->group(function () {
    Route::get('/',[BranchController::class , 'index'])
        ->middleware('permission:branches.view');
    Route::post('/',[BranchController::class , 'store'])
        ->middleware('permission:branches.create');
    Route::get('/{id}',[BranchController::class , 'show'])
        ->middleware('permission:branches.view');
    Route::put('/{id}',[BranchController::class , 'update'])
        ->middleware('permission:branches.edit');
    Route::delete('/{id}',[BranchController::class , 'destroy'])
        ->middleware('permission:branches.deactivate');

    Route::patch('/{id}/toggle-status',[BranchController::class , 'toggleStatus'])
        ->middleware('permission:branches.toggle');
    Route::patch('/{id}/set-main',[BranchController::class , 'setMainBranch'])
        ->middleware('permission:branches.set_main');
});