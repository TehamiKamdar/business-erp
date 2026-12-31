<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'success' => true,
        'application' => 'Business ERP',
        'message' => 'API is running successfully',
    ]);
});

Route::post('/login', [AuthController::class, 'login'])->middleware("throttle:5,1");

Route::middleware('auth:sanctum')->group(function () {
    
    // Authenticated routes
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    require __DIR__ . '/platform.php';
    require __DIR__ . '/audit.php';
    require __DIR__ . '/product-catalog.php';
    require __DIR__ . '/suppliers.php';
    require __DIR__ . '/purchasing.php';
    require __DIR__ . '/inventory.php';
    require __DIR__ . '/sales.php';
    require __DIR__ . '/deliveries.php';
    require __DIR__ . '/accounting.php';
    require __DIR__ . '/customer.php';
    require __DIR__ . '/reports.php';
    require __DIR__ . '/hr.php';
    require __DIR__ . '/branches.php';

    // Test Routes
    Route::get('/test-permission', function () {
        return response()->json([
            'success' => true,
            'message' => 'Permission granted.',
        ]);
    })->middleware('permission:products.view');
});