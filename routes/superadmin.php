<?php

use App\Http\Controllers\ExcelImportController;
use App\Http\Controllers\SuperAdmin\AuthController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/login', [AuthController::class, 'login']);

// Authenticated routes
Route::middleware('auth:sanctum')->group(function () {

    // Logout
    Route::post('/logout', [AuthController::class, 'logout']);

    // Excel
    Route::prefix('excel')->group(function () {
        Route::get('/imports', [ExcelImportController::class, 'index']);
        Route::get('/imports/config', [ExcelImportController::class, 'getConfig']);
        Route::post('/import', [ExcelImportController::class, 'store']);
        Route::get('/imports/{id}', [ExcelImportController::class, 'show']);
        Route::post('/imports/{id}/rows', [ExcelImportController::class, 'storeRow']);
        Route::match(['put', 'patch'], '/imports/{id}/rows/{rowId}', [ExcelImportController::class, 'updateRow']);
        Route::delete('/imports/{id}', [ExcelImportController::class, 'destroy']);
    });

});
