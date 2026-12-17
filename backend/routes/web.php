<?php

use App\Events\TestBroadcast;
use Illuminate\Support\Facades\Route;

if (app()->environment('local')) {
    Route::get('/broadcast-test', function () {
        broadcast(new TestBroadcast('TradeFlow real-time event working!'));

        return response()->json([
            'success' => true,
            'message' => 'Broadcast event dispatched successfully.',
        ]);
    });
}