<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ErpSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 外部 ERP 系統同步回呼（Webhook）控制器。
 * 不走 Sanctum 使用者登入，改採 X-Webhook-Signature（HMAC-SHA256）常數時間驗簽與 event_id 冪等防重。
 */
class ErpWebhookController extends Controller
{
    public function __construct(
        private readonly ErpSyncService $erpSyncService,
    ) {}

    /**
     * 接收 ERP 單號立帳回呼（HMAC 驗簽與冪等防重）
     *
     * 驗證 `X-Webhook-Signature` 標頭的 HMAC-SHA256 簽章；首次事件寫回採購單 ERP 單號與稽核紀錄，重複投遞相同 `event_id` 則冪等略過並回傳 200 OK。
     *
     * @unauthenticated
     */
    public function sync(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        $signature = $request->header('X-Webhook-Signature');

        // 1. 優先執行常數時間 HMAC-SHA256 驗簽，避免未授權請求觸發欄位驗證或查詢資料庫
        if (! $this->erpSyncService->verifySignature($rawPayload, $signature)) {
            return response()->json([
                'message' => 'Webhook HMAC-SHA256 簽章驗證失敗。',
            ], 401);
        }

        // 2. 驗證回呼必要欄位（同時供 Scramble 產出 OpenAPI 3.1 請求結構）
        $request->validate([
            /** 外部 ERP 系統唯一事件編號（冪等防重鍵）。 @example evt_erp_po_202612_001_a1 */
            'event_id' => ['required', 'string', 'max:120'],
            /** 本系統採購單號。 @example PO-202612-001 */
            'order_no' => ['required', 'string', 'max:40'],
            /** 外部 ERP 系統產生的正式採購單號。 @example ERP-202612-8801 */
            'erp_po_no' => ['required', 'string', 'max:60'],
        ], [
            'event_id.required' => '缺少外部事件編號（event_id）。',
            'order_no.required' => '缺少採購單號（order_no）。',
            'erp_po_no.required' => '缺少 ERP 單號（erp_po_no）。',
        ]);

        // 3. 委派核心服務執行冪等寫入與稽核留痕
        $result = $this->erpSyncService->handleWebhook($rawPayload, $signature);

        return response()->json([
            'data' => $result,
        ], 200);
    }
}
