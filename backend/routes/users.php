<?php

use App\Http\Controllers\Api\UserManagement\UserController;
use Illuminate\Support\Facades\Route;

// Write your routes here
Route::middleware('active.branch')->prefix('users')->group(function () {
    Route::get('/', [UserController::class, 'index'])->middleware('permission:users.view');
    Route::post('/', [UserController::class, 'store'])->middleware('permission:users.create');
    Route::put('/{id}', [UserController::class, 'update'])->middleware('permission:users.edit');
});