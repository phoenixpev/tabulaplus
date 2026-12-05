<?php

declare(strict_types=1);

use App\Http\Controllers\DemoPersonaController;
use App\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

Route::get('/', [OrderController::class, 'index'])->name('orders.index');
Route::post('/demo/persona', [DemoPersonaController::class, 'store'])->name('demo.persona.store');
