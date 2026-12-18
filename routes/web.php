<?php

use App\Http\Controllers\Web\DemoSessionController;
use App\Http\Controllers\Web\PurchaseOrderWebController;
use Illuminate\Support\Facades\Route;

// 企業採購簽核後台網頁入口（與 /api/v1 共用 Service 與 PurchaseOrderPolicy）
Route::get('/', [PurchaseOrderWebController::class, 'index'])
    ->name('web.orders.index');

// 展示環境角色切換與重置範例資料
Route::post('/demo/switch-role', [DemoSessionController::class, 'switchRole'])
    ->name('web.demo.switch-role');
Route::post('/demo/reset', [DemoSessionController::class, 'reset'])
    ->name('web.demo.reset');
