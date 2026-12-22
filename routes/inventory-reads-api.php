<?php

use App\Http\Controllers\Api\V1\InventoryReadController;
use App\Http\Controllers\Api\V1\WarehouseController;
use Illuminate\Support\Facades\Route;

Route::middleware('api.ability:inventory:read')->group(function () {
    Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
    Route::prefix('inventory')->name('inventory.')->controller(InventoryReadController::class)->group(function () {
        Route::get('balances', 'balances')->name('balances');
        Route::get('movements', 'movements')->name('movements');
        Route::post('barcodes/resolve', 'resolve')->name('barcodes.resolve');
    });
});
