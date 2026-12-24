<?php

use Helper\AdminController;
use Helper\Speak;
use Illuminate\Support\Facades\Route;

// /api/admin/extensions/helper. Administrators only, that is what this area of the panel checks.
Route::middleware(Speak::class)->group(function (): void {
    Route::get('/', [AdminController::class, 'state']);
    Route::put('/', [AdminController::class, 'save']);
    Route::post('/test', [AdminController::class, 'test'])->middleware('throttle:10,1,helpx-test');
    Route::get('/servers', [AdminController::class, 'servers']);
});
