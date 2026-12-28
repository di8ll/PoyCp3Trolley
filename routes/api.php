<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\POYTrolleyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\POYTrolleyCp3Controller;

Route::prefix('dashboard')->group(function () {
    Route::get('/kpi', [DashboardController::class, 'kpi']);
    Route::get('/shift', [DashboardController::class, 'shift']);
    Route::get('/trolley-progress', [DashboardController::class, 'trolleyProgress']);
});

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

Route::get('/trolley-transactions/test-connection', [POYTrolleyController::class, 'testConnection']);
Route::get('/trolley-transactions', [POYTrolleyController::class, 'index']);
Route::get('/trolley-transactions/count', [POYTrolleyController::class, 'count']);
Route::get('/trolley-transactions/merge', [POYTrolleyController::class, 'getMerge']);
Route::get('/trolley-transactions/trolleys', [POYTrolleyController::class, 'getTrackingTrolley']);

Route::post('/trolley-transaction', [POYTrolleyController::class, 'storefastbaru'])
    ->middleware('throttle:fast-scan');

Route::post('/trolley-transaction-baru', [POYTrolleyController::class, 'storefastkeren'])
    ->middleware('throttle:fast-scan');

// ===============================
// CP3 TROLLEY
// ===============================
Route::prefix('trolley-transactions-cp3')
    ->middleware('throttle:fast-scan')
    ->controller(POYTrolleyCp3Controller::class)
    ->group(function () {
        Route::get('/test-connection', 'testConnection');
        Route::get('/', 'index');
        Route::get('/count', 'count');
        Route::get('/merge', 'getMerge');
        Route::get('/trolleys', 'getTrackingTrolley');

        // Session (dipakai bersama semua device)
        Route::get('/session', 'getSession');
        Route::post('/session', 'markSession');
        Route::post('/session/end', 'endSession');
        Route::post('/session/finish', 'finishSession');

        Route::post('/', 'storefastbaru');
    });