<?php

use App\Http\Controllers\Api\MobileController;
use Illuminate\Support\Facades\Route;

/*
| Saha satış mobil uygulaması API'si. Kimlik: Sanctum token (Authorization: Bearer ...).
| Yetki: web ile aynı Gate'ler (orders.create). Satışçı yalnızca kendi carilerini görür.
*/
Route::post('/mobile/login', [MobileController::class, 'login'])->middleware('throttle:5,1');

Route::middleware(['auth:sanctum', 'can:orders.create', 'throttle:60,1'])->prefix('mobile')->group(function () {
    Route::post('/logout', [MobileController::class, 'logout']);
    Route::get('/sync', [MobileController::class, 'sync']);
    Route::get('/orders', [MobileController::class, 'orders']);
    Route::post('/orders', [MobileController::class, 'storeOrder']);
});
