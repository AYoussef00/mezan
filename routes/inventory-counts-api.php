<?php

use App\Http\Controllers\Api\V1\StockCountController;
use Illuminate\Support\Facades\Route;

Route::prefix('stock-counts')->name('stock-counts.')->controller(StockCountController::class)
    ->whereNumber('stockCount')->group(function () {
        Route::middleware('api.ability:inventory:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{stockCount}', 'show')->name('show');
        });
        Route::middleware('api.ability:inventory:write')->group(function () {
            Route::post('/', 'store')->name('store');
            Route::match(['put', 'patch'], '{stockCount}', 'update')->name('update');
            Route::post('{stockCount}/submit', 'submit')->name('submit');
            Route::post('{stockCount}/recount', 'recount')->name('recount');
            Route::post('{stockCount}/approve', 'approve')->name('approve');
        });
    });
