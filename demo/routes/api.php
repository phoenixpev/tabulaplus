<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OrderDataController;
use Illuminate\Support\Facades\Route;

Route::get('/orders', OrderDataController::class)->name('api.orders.index');
