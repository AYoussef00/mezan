<?php

use App\Http\Controllers\Api\V1\StockTransferController;
use Illuminate\Support\Facades\Route;

Route::prefix('stock-transfers')->name('stock-transfers.')->controller(StockTransferController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index')->middleware('api.ability:inventory:read');
        Route::get('{stockTransfer}', 'show')->name('show')->middleware('api.ability:inventory:read');
        Route::post('/', 'store')->name('store')->middleware('api.ability:inventory:write');
        Route::match(['put', 'patch'], '{stockTransfer}', 'update')->name('update')
            ->middleware(['api.ability:inventory:write', 'api.edit_lock']);
        Route::post('{stockTransfer}/{action}', 'transition')->name('transition')
            ->whereIn('action', ['approve', 'ship', 'receive', 'direct', 'cancel', 'return', 'shortage'])
            ->middleware(['api.ability:inventory:write', 'api.edit_lock']);
    });
