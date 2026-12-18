<?php

use App\Http\Controllers\Web\ArchitectureController;
use App\Http\Controllers\Web\DemoSessionController;
use App\Http\Controllers\Web\PurchaseOrderWebController;
use App\Http\Controllers\Web\SecurityLabController;
use Illuminate\Support\Facades\Route;

// 企業採購簽核後台網頁入口（與 /api/v1 共用 Service 與 PurchaseOrderPolicy）
Route::get('/', [PurchaseOrderWebController::class, 'index'])
    ->name('web.orders.index');
Route::get('/orders/create', [PurchaseOrderWebController::class, 'create'])
    ->name('web.orders.create');
Route::post('/orders', [PurchaseOrderWebController::class, 'store'])
    ->name('web.orders.store');
Route::get('/orders/{purchaseOrder}', [PurchaseOrderWebController::class, 'show'])
    ->whereNumber('purchaseOrder')
    ->name('web.orders.show');
Route::put('/orders/{purchaseOrder}/resubmit', [PurchaseOrderWebController::class, 'resubmit'])
    ->whereNumber('purchaseOrder')
    ->name('web.orders.resubmit');
Route::post('/orders/{purchaseOrder}/approve', [PurchaseOrderWebController::class, 'approve'])
    ->whereNumber('purchaseOrder')
    ->name('web.orders.approve');
Route::post('/orders/{purchaseOrder}/reject', [PurchaseOrderWebController::class, 'reject'])
    ->whereNumber('purchaseOrder')
    ->name('web.orders.reject');
Route::post('/orders/{purchaseOrder}/erp-retry', [PurchaseOrderWebController::class, 'retryErp'])
    ->whereNumber('purchaseOrder')
    ->name('web.orders.erp-retry');

// 展示環境角色切換與重置範例資料
Route::post('/demo/switch-role', [DemoSessionController::class, 'switchRole'])
    ->name('web.demo.switch-role');
Route::post('/demo/reset', [DemoSessionController::class, 'reset'])
    ->middleware('throttle:10,1')
    ->name('web.demo.reset');

// 系統防護與異常演練中心（四項防禦實打後端 Service / Policy）
Route::get('/security-lab', [SecurityLabController::class, 'index'])
    ->name('web.security-lab.index');
Route::post('/security-lab/run/{scenario}', [SecurityLabController::class, 'run'])
    ->whereIn('scenario', ['tamper', 'race', 'webhook', 'idor'])
    ->middleware('throttle:30,1')
    ->name('web.security-lab.run');

// 系統架構與上線 12 項品質檢查清單
Route::get('/architecture', [ArchitectureController::class, 'index'])
    ->name('web.architecture.index');
