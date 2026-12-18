<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ApprovePurchaseOrderRequest;
use App\Http\Requests\Api\ListPurchaseOrdersRequest;
use App\Http\Requests\Api\RejectPurchaseOrderRequest;
use App\Http\Requests\Api\ResubmitPurchaseOrderRequest;
use App\Http\Requests\Api\StorePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Services\ErpSyncService;
use App\Services\PurchaseApprovalService;
use App\Services\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * 企業採購單對外 RESTful API 控制器（v1）。
 * 僅負責請求接收、權限把關與資源序列化，所有商業邏輯統一委託核心 Services 執行。
 */
class PurchaseOrderApiController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderService $purchaseOrderService,
        private readonly PurchaseApprovalService $approvalService,
        private readonly ErpSyncService $erpSyncService,
    ) {}

    /**
     * 取得採購單列表（游標分頁）
     *
     * 依登入者角色與部門自動過濾可見採購單（排除他人草稿），支援狀態篩選、單號／事由關鍵字搜尋與游標分頁。
     */
    public function index(ListPurchaseOrdersRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', PurchaseOrder::class);

        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $status = $validated['status'] ?? null;
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $query = PurchaseOrder::query()
            ->visibleTo($request->user())
            ->with(['applicant', 'department']);

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(static function ($subQuery) use ($search): void {
                $subQuery->where('order_no', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%");
            });
        }

        // 依建立時間與主鍵倒序搭配游標分頁，對齊複合索引並維持穩定排序
        $orders = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);

        return PurchaseOrderResource::collection($orders);
    }

    /**
     * 建立採購單並立即送審
     *
     * 無視前端傳入的任何總額或小計欄位，由後端 PHP BCMath 精確重算金額並依核決規則鎖定簽核路線；財務主管不開放建單（403）。
     */
    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $order = $this->purchaseOrderService->createAndSubmit(
            $request->user(),
            $request->validated()
        );

        $order->loadMissing('approvalLogs.actor');

        return (new PurchaseOrderResource($order))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * 檢視單筆採購單詳情
     *
     * 回傳採購主單、品項明細與不可竄改簽核歷程；跨部門、他人草稿或無權檢視統一回傳 403 Forbidden。
     */
    public function show(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('view', $purchaseOrder);

        $purchaseOrder->load(['applicant', 'department', 'items', 'approvalLogs.actor']);

        return new PurchaseOrderResource($purchaseOrder);
    }

    /**
     * 退回採購單修改並重新送審
     *
     * 僅原申請人本人可對已退回狀態（rejected）的採購單修改明細與說明重送；版次加一並依最新金額重算路線從第一關重走。
     */
    public function resubmit(ResubmitPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        $updated = $this->purchaseOrderService->resubmit(
            $purchaseOrder,
            $request->user(),
            $request->validated()
        );

        $updated->loadMissing('approvalLogs.actor');

        return new PurchaseOrderResource($updated);
    }

    /**
     * 核准採購單
     *
     * 於資料庫交易與悲觀行鎖內推進至下一關或結案拋轉入 ERP；無權或自審回傳 403，連點重複送出或非待審狀態回傳 409 Conflict。
     */
    public function approve(ApprovePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        $updated = $this->approvalService->approve(
            $purchaseOrder,
            $request->user(),
            $request->validated('comment')
        );

        $updated->loadMissing('approvalLogs.actor');

        return new PurchaseOrderResource($updated);
    }

    /**
     * 退回採購單
     *
     * 強制填寫退回原因並將單據狀態轉為 rejected 供原申請人修改重送；缺原因回傳 422，無權回傳 403，非待審回傳 409。
     */
    public function reject(RejectPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        $updated = $this->approvalService->reject(
            $purchaseOrder,
            $request->user(),
            $request->validated('reason')
        );

        $updated->load(['applicant', 'department', 'items', 'approvalLogs.actor']);

        return new PurchaseOrderResource($updated);
    }

    /**
     * 財務主管手動重新拋轉 ERP
     *
     * 針對已核准但 ERP 拋轉失敗（failed）之採購單重新送出至 ERP 系統並寫回 ERP 單號；限財務主管操作（不分金額），非失敗狀態回傳 409。
     */
    public function erpRetry(Request $request, PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('retryErp', $purchaseOrder);

        $updated = $this->erpSyncService->retryFailedSync(
            $purchaseOrder,
            $request->user()
        );

        $updated->loadMissing('approvalLogs.actor');

        return new PurchaseOrderResource($updated);
    }
}
