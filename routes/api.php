<?php

use App\Http\Controllers\Api\V1\ErpWebhookController;
use App\Http\Controllers\Api\V1\PurchaseOrderApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 對外 RESTful API 路由（/api/v1）
|--------------------------------------------------------------------------
| 採購單管理與簽核端點統一由 Laravel Sanctum（auth:sanctum）認證，
| 並由 PurchaseOrderPolicy 進行跨部門隔離與物件層級權限把關。
*/

Route::prefix('v1')->group(function (): void {
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/purchase-orders', [PurchaseOrderApiController::class, 'index'])
            ->name('api.v1.purchase-orders.index');

        Route::post('/purchase-orders', [PurchaseOrderApiController::class, 'store'])
            ->name('api.v1.purchase-orders.store');

        Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderApiController::class, 'show'])
            ->whereNumber('purchaseOrder')
            ->name('api.v1.purchase-orders.show');

        Route::put('/purchase-orders/{purchaseOrder}/resubmit', [PurchaseOrderApiController::class, 'resubmit'])
            ->whereNumber('purchaseOrder')
            ->name('api.v1.purchase-orders.resubmit');

        Route::post('/purchase-orders/{purchaseOrder}/approve', [PurchaseOrderApiController::class, 'approve'])
            ->whereNumber('purchaseOrder')
            ->name('api.v1.purchase-orders.approve');

        Route::post('/purchase-orders/{purchaseOrder}/reject', [PurchaseOrderApiController::class, 'reject'])
            ->whereNumber('purchaseOrder')
            ->name('api.v1.purchase-orders.reject');

        Route::post('/purchase-orders/{purchaseOrder}/erp-retry', [PurchaseOrderApiController::class, 'erpRetry'])
            ->whereNumber('purchaseOrder')
            ->name('api.v1.purchase-orders.erp-retry');
    });

    // 外部 ERP 系統回呼端點：改由 HMAC-SHA256 簽章驗證、event_id 冪等防重與節流把關
    Route::post('/webhooks/erp-sync', [ErpWebhookController::class, 'sync'])
        ->middleware('throttle:60,1')
        ->name('api.v1.webhooks.erp-sync');
});
