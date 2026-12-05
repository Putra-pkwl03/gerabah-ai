<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\DesignController;
use App\Http\Controllers\Api\FonnteWebhookController;
use App\Http\Controllers\Api\PublicController;

Route::prefix('public')->group(function () {
    Route::get('/catalog', [PublicController::class, 'catalog']);
    Route::post('/designs/generate', [DesignController::class, 'generate'])->middleware('throttle:8,1');
    Route::get('/designs/{design_code}', [DesignController::class, 'show']);
});

Route::post('/webhook/whatsapp', FonnteWebhookController::class)
    ->middleware('throttle:30,1');

Route::prefix('admin')->group(function () {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:6,1');
    Route::middleware(['auth:sanctum', 'admin'])->group(function () {
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::get('/session', [AdminAuthController::class, 'session']);
        Route::get('/overview', [AdminController::class, 'overview']);
        Route::get('/capacities', [AdminController::class, 'capacities']);
        Route::put('/capacities/{capacity}', [AdminController::class, 'updateCapacity']);
        Route::post('/designs/generate', [DesignController::class, 'generateForAdmin'])->middleware('throttle:8,1');
        Route::get('/designs', [AdminController::class, 'designs']);
        Route::post('/designs/{design_code}/publish', [AdminController::class, 'publishDesign']);
        Route::get('/products', [AdminController::class, 'products']);
        Route::post('/products', [AdminController::class, 'storeProduct']);
        Route::put('/products/{product}', [AdminController::class, 'updateProduct']);
        Route::delete('/products/{product}', [AdminController::class, 'deleteProduct']);
        Route::get('/orders', [AdminController::class, 'orders']);
        Route::get('/orders/payments', [AdminController::class, 'paymentQueue']);
        Route::post('/orders', [AdminController::class, 'storeOrder']);
        Route::patch('/orders/{order}', [AdminController::class, 'updateOrder']);
        Route::get('/settings', [AdminController::class, 'settings']);
        Route::put('/settings', [AdminController::class, 'updateSettings']);
    });
});
