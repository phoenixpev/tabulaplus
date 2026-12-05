<?php

declare(strict_types=1);

use App\Http\Controllers\DemoOrdersShowcaseController;
use App\Http\Controllers\DemoPersonaController;
use App\Http\Controllers\OrderController;
use App\Tables\HeadlessOrdersTable;
use App\Tables\OrdersTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', [OrderController::class, 'index'])->name('orders.index');
Route::post('/demo/persona', [DemoPersonaController::class, 'store'])->name('demo.persona.store');

Route::table('/demo/orders', OrdersTable::class)
    ->name('demo.orders')
    ->withPage('Demo/Orders', static fn (Request $request): array => [
        'showcase' => app(OrdersTable::class)->showcaseOptions($request),
    ]);

Route::post('/demo/orders/showcase', [DemoOrdersShowcaseController::class, 'store'])
    ->name('demo.orders.showcase');

Route::table('/demo/headless', HeadlessOrdersTable::class)
    ->name('demo.headless')
    ->withPage('Demo/Headless');
