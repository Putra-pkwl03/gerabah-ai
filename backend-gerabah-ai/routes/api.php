<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| All routes here are prefixed with /api automatically.
|
*/

Route::get('/health', fn () => response()->json([
    'status' => 'ok',
    'service' => 'backend-gerabah-ai',
    'app' => config('app.name'),
    'environment' => app()->environment(),
    'time' => now()->toIso8601String(),
]));

Route::get('/version', fn () => response()->json([
    'name' => config('app.name'),
    'laravel' => app()->version(),
    'php' => PHP_VERSION,
]));
