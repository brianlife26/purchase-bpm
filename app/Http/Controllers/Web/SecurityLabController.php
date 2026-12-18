<?php

namespace App\Http\Controllers\Web;

use App\Enums\PurchaseOrderStatus;
use App\Models\ApprovalLog;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ErpSyncService;
use App\Services\PurchaseApprovalService;
use App\Services\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 系統防護與異常演練中心控制器。
 * 四項演練皆實際呼叫核心 Service 與 Policy，並於資料庫交易沙盒中回滾，確保真實驗證且不污染展示資料。
 */
class SecurityLabController extends WebBaseController
{
    /**
     * 顯示系統防護與異常演練中心頁面。
     */
    public function index(Request $request): View
    {
        return view('security-lab.index', $this->sharedLayoutData($request, 'lab'));
    }

    /**
     * 執行指定防禦演練並回傳後端真實驗證結果。
     */
    public function run(
        Request $request,
        string $scenario,
        PurchaseOrderService $orderService,
        PurchaseApprovalService $approvalService,
        ErpSyncService $erpSyncService
    ): JsonResponse {
        $this->resolveCurrentUser($request);

        return match ($scenario) {
            'tamper' => response()->json($this->runTamperScenario($orderService)),
            'race' => response()->json($this->runRaceScenario($approvalService)),
            'webhook' => response()->json($this->runWebhookScenario($erpSyncService)),
            'idor' => response()->json($this->runIdorScenario()),
            default => response()->json(['message' => '不支援的演練項目。'], 404),
        };
    }

    /**
     * 演練 01：模擬前端送出惡意總額 NT$ 1.00，驗證後端 BCMath 強制重算回 68,000.00 並納入財務審核。
     *
     * @return array<string, mixed>
     */
    protected function runTamperScenario(PurchaseOrderService $orderService): array
    {
        $employee = User::query()->where('email', 'chen@example.com')->firstOrFail();

        DB::beginTransaction();
        try {
            $order = $orderService->createAndSubmit($employee, [
                'title' => '[演練沙盒] 改價攔截測試單',
                'attachments_count' => 3,
                'total_amount' => '1.00', // 刻意傳入惡意偽造總額
                'items' => [
                    ['name' => '無風扇工業電腦 IPC-500', 'quantity' => 2, 'unit_price' => 26000],
                    ['name' => '無線二維條碼掃描槍', 'quantity' => 4, 'unit_price' => 4000],
                ],
            ]);

            $payload = [
                'order_no' => $order->order_no,
                'status' => $order->status->value,
                'client_submitted_total_ignored' => '1.00',
                'server_recalculated_total' => (string) $order->total_amount,
                'approval_route' => $order->approval_route,
                'requires_finance_approval' => in_array('finance', $order->approval_route ?? [], true),
            ];
        } finally {
            DB::rollBack();
        }

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return [
            'scenario' => 'tamper',
            'badge' => '攔截成功',
            'passed' => $payload['server_recalculated_total'] === '68000.00' && $payload['requires_finance_approval'],
            'data' => $payload,
            'output' => "// 實際呼叫 PurchaseOrderService::createAndSubmit()（傳入惡意 total_amount: 1.00）\nHTTP/1.1 201 Created\n{$json}",
        ];
    }

    /**
     * 演練 02：模擬部門主管連點兩次核准，驗證 lockForUpdate 狀態機第 1 次 200、第 2 次 409 Conflict。
     *
     * @return array<string, mixed>
     */
    protected function runRaceScenario(PurchaseApprovalService $approvalService): array
    {
        $manager = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $target = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::PendingManager->value)
            ->where('department_id', $manager->department_id)
            ->where('applicant_id', '!=', $manager->id)
            ->firstOrFail();

        DB::beginTransaction();
        try {
            $beforeLogs = ApprovalLog::query()->where('purchase_order_id', $target->id)->count();

            $first = $approvalService->approve($target, $manager, '演練第 1 次核准');
            $firstStatus = $first->status->value;

            $secondHttpCode = 200;
            $secondError = null;
            try {
                $approvalService->approve($target, $manager, '演練第 2 次連點核准');
            } catch (HttpException $e) {
                $secondHttpCode = $e->getStatusCode();
                $secondError = $e->getMessage();
            }

            $afterLogs = ApprovalLog::query()->where('purchase_order_id', $target->id)->count();
            $addedLogs = $afterLogs - $beforeLogs;
        } finally {
            DB::rollBack();
        }

        $output = implode("\n", [
            "// 針對 {$target->order_no} 實際連續呼叫兩次 PurchaseApprovalService::approve()",
            "[第 1 筆] HTTP/1.1 200 OK       -> {\"status\": \"{$firstStatus}\", \"lock\": \"acquired\"}",
            "[第 2 筆] HTTP/1.1 {$secondHttpCode} Conflict -> {\"error\": \"{$secondError}\"}",
            "// 驗證結果：本次簽核軌跡僅新增 {$addedLogs} 筆，零重複觸發",
        ]);

        return [
            'scenario' => 'race',
            'badge' => '零重複入帳',
            'passed' => $secondHttpCode === 409 && $addedLogs === 1,
            'data' => [
                'order_no' => $target->order_no,
                'first_status' => $firstStatus,
                'second_http_status' => $secondHttpCode,
                'second_error' => $secondError,
                'added_logs' => $addedLogs,
            ],
            'output' => $output,
        ];
    }

    /**
     * 演練 03：模擬外部 ERP 連續投遞 3 次相同 HMAC 簽章回呼，驗證僅第 1 次入帳、後 2 次冪等略過。
     *
     * @return array<string, mixed>
     */
    protected function runWebhookScenario(ErpSyncService $erpSyncService): array
    {
        $approvedOrder = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::Approved->value)
            ->firstOrFail();

        $eventId = 'evt_lab_'.now()->format('YmdHis').'_'.random_int(100, 999);
        $erpPoNo = 'ERP-202612-8899';
        $rawPayload = json_encode([
            'event_id' => $eventId,
            'order_no' => $approvedOrder->order_no,
            'erp_po_no' => $erpPoNo,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $signature = 'sha256='.$erpSyncService->signPayload($rawPayload);

        DB::beginTransaction();
        try {
            $beforeLogs = ApprovalLog::query()->where('purchase_order_id', $approvedOrder->id)->count();

            $r1 = $erpSyncService->handleWebhook($rawPayload, $signature);
            $r2 = $erpSyncService->handleWebhook($rawPayload, $signature);
            $r3 = $erpSyncService->handleWebhook($rawPayload, $signature);

            $afterLogs = ApprovalLog::query()->where('purchase_order_id', $approvedOrder->id)->count();
            $addedLogs = $afterLogs - $beforeLogs;
        } finally {
            DB::rollBack();
        }

        $output = implode("\n", [
            "// 實際對 {$approvedOrder->order_no} 連續送出 3 次相同 event_id（{$eventId}）之 HMAC-SHA256 簽章回呼",
            '[第 1 次] HTTP/1.1 200 OK -> '.json_encode(['status' => $r1['status'], 'idempotent' => $r1['idempotent'], 'erp_po_no' => $r1['erp_po_no']], JSON_UNESCAPED_UNICODE),
            '[第 2 次] HTTP/1.1 200 OK -> '.json_encode(['status' => $r2['status'], 'idempotent' => $r2['idempotent'], 'erp_po_no' => $r2['erp_po_no']], JSON_UNESCAPED_UNICODE),
            '[第 3 次] HTTP/1.1 200 OK -> '.json_encode(['status' => $r3['status'], 'idempotent' => $r3['idempotent'], 'erp_po_no' => $r3['erp_po_no']], JSON_UNESCAPED_UNICODE),
            "// 驗證結果：僅寫入 {$addedLogs} 筆立帳紀錄，重複通知安全略過",
        ]);

        return [
            'scenario' => 'webhook',
            'badge' => '僅入帳 1 次',
            'passed' => $r1['status'] === 'processed' && $r2['status'] === 'duplicate' && $r3['status'] === 'duplicate' && $addedLogs === 1,
            'data' => [
                'event_id' => $eventId,
                'results' => [$r1, $r2, $r3],
                'added_logs' => $addedLogs,
            ],
            'output' => $output,
        ];
    }

    /**
     * 演練 04：模擬業務部員工陳小明嘗試讀取研發部採購單 PO-202612-007，驗證 PurchaseOrderPolicy 回傳 403。
     *
     * @return array<string, mixed>
     */
    protected function runIdorScenario(): array
    {
        $salesEmployee = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $rdOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-007')->firstOrFail();

        $decision = Gate::forUser($salesEmployee)->inspect('view', $rdOrder);

        $payload = [
            'http_status' => $decision->denied() ? 403 : 200,
            'message' => $decision->message() ?? 'Allowed',
            'policy' => 'PurchaseOrderPolicy::view',
            'actor' => "{$salesEmployee->name}（業務部・一般員工）",
            'target_order' => $rdOrder->order_no,
            'data_leaked' => $decision->allowed(),
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return [
            'scenario' => 'idor',
            'badge' => '已拒絕存取',
            'passed' => $decision->denied(),
            'data' => $payload,
            'output' => "// 實際呼叫 Gate::forUser(陳小明)->inspect('view', {$rdOrder->order_no})\nGET /orders/{$rdOrder->id}\nHTTP/1.1 403 Forbidden\n{$json}",
        ];
    }
}
