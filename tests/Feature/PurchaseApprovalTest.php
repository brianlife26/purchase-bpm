<?php

namespace Tests\Feature;

use App\Enums\ApprovalAction;
use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\ApprovalLog;
use App\Models\ApprovalRule;
use App\Models\Department;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ErpSyncService;
use App\Services\PurchaseApprovalService;
use App\Services\PurchaseOrderService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * 採購多層簽核引擎、權限隔離、ERP 冪等回呼與四大資安防線整合測試。
 */
class PurchaseApprovalTest extends TestCase
{
    use RefreshDatabase;

    private PurchaseOrderService $orderService;

    private PurchaseApprovalService $approvalService;

    private ErpSyncService $erpService;

    private PurchaseOrderPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DemoDataSeeder::class);

        $this->orderService = app(PurchaseOrderService::class);
        $this->approvalService = app(PurchaseApprovalService::class);
        $this->erpService = new ErpSyncService('test-erp-hmac-secret');
        $this->policy = new PurchaseOrderPolicy;
    }

    private function userByEmail(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    public function test_tampered_frontend_total_amount_is_ignored_and_recalculated_by_bcmath(): void
    {
        $chen = $this->userByEmail('chen@example.com');

        // 模擬前端竄改 total_amount 為 1000 企圖繞過財務複審，實際明細加總為 85,000.00
        $order = $this->orderService->createAndSubmit($chen, [
            'title' => '前端改價防禦測試單',
            'total_amount' => 1000,
            'attachments_count' => 3,
            'items' => [
                ['name' => '商務筆電', 'quantity' => 2, 'unit_price' => '35000.00', 'subtotal' => 500],
                ['name' => '投影機', 'quantity' => 1, 'unit_price' => '15000.00', 'subtotal' => 500],
            ],
        ]);

        $this->assertSame('85000.00', (string) $order->total_amount);
        $this->assertSame(PurchaseOrderStatus::PendingManager, $order->status);
        $this->assertSame(['manager', 'finance'], $order->approval_route);
    }

    public function test_approval_route_is_locked_upon_submission_even_if_rules_change_later(): void
    {
        $chen = $this->userByEmail('chen@example.com');
        $lin = $this->userByEmail('lin@example.com');

        $order = $this->orderService->createAndSubmit($chen, [
            'title' => '路線鎖定驗證單',
            'attachments_count' => 3,
            'items' => [
                ['name' => '伺服器主機', 'quantity' => 1, 'unit_price' => '60000.00'],
            ],
        ]);

        $this->assertSame(['manager', 'finance'], $order->approval_route);

        // 簽核途中管理員調高財務門檻至 100,000，既有已送審單據仍應維持原鎖定路線
        ApprovalRule::query()
            ->where('approver_role', UserRole::Finance->value)
            ->update(['min_amount' => '100000.00']);

        $afterManager = $this->approvalService->approve($order, $lin, '部門初審核准');

        $this->assertSame(PurchaseOrderStatus::PendingFinance, $afterManager->status);
    }

    public function test_double_click_approval_returns_409_conflict_for_both_single_and_multi_step_orders(): void
    {
        $lin = $this->userByEmail('lin@example.com');

        // 案例 A：未滿五萬單 #2，主管核准即結案並由 afterCommit 自動拋轉 ERP，連點第二次須回傳 409 Conflict
        $smallOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-002')->firstOrFail();
        $approved = $this->approvalService->approve($smallOrder, $lin, '小額單一次核准');
        $this->assertSame(PurchaseOrderStatus::Approved, $approved->status);
        $this->assertSame(ErpSyncStatus::Synced, $approved->erp_sync_status);
        $this->assertNotNull($approved->erp_po_no);

        try {
            $this->approvalService->approve($smallOrder, $lin, '連點第二次');
            $this->fail('未滿五萬單連點重複核准應拋出 409 HttpException。');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }

        // 案例 B：滿五萬單 #1，主管核准後流轉至財務，連點第二次須回傳 409 Conflict
        $largeOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-001')->firstOrFail();
        $forwarded = $this->approvalService->approve($largeOrder, $lin, '初審核准轉財務');
        $this->assertSame(PurchaseOrderStatus::PendingFinance, $forwarded->status);

        try {
            $this->approvalService->approve($largeOrder, $lin, '主管連點第二次');
            $this->fail('已流轉下一關之單據重複核准應拋出 409 HttpException。');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_manager_self_submitted_small_order_skips_to_finance_and_remains_visible_to_finance_after_approval(): void
    {
        $lin = $this->userByEmail('lin@example.com');
        $wang = $this->userByEmail('wang@example.com');

        // 部門主管自提 15,000 元小額單（未滿五萬），依 SoD 應自動跳關直送財務主管
        $order = $this->orderService->createAndSubmit($lin, [
            'title' => '業務部主管自提小額設備採購',
            'attachments_count' => 1,
            'items' => [
                ['name' => '簡報雷射筆與轉接器組', 'quantity' => 3, 'unit_price' => '5000.00'],
            ],
        ]);

        $this->assertSame('15000.00', (string) $order->total_amount);
        $this->assertSame(PurchaseOrderStatus::PendingFinance, $order->status);
        $this->assertSame(['finance'], $order->approval_route);

        // 禁止自審（SoD）：林志強不可核准自己的單
        $this->assertTrue($this->policy->approve($lin, $order)->denied());
        try {
            $this->approvalService->approve($order, $lin, '嘗試自審');
            $this->fail('申請人自審應拋出 AuthorizationException。');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 財務主管核准結案後，雖然金額未滿 50,000，但因路線含 finance，財務主管仍須可見此單
        $finalOrder = $this->approvalService->approve($order, $wang, '財務複審核准');
        $this->assertSame(PurchaseOrderStatus::Approved, $finalOrder->status);
        $this->assertTrue($this->policy->view($wang, $finalOrder)->allowed());
        $this->assertTrue(
            PurchaseOrder::query()->visibleTo($wang)->whereKey($finalOrder->id)->exists()
        );
    }

    public function test_cross_department_idor_protection_and_draft_isolation(): void
    {
        $chen = $this->userByEmail('chen@example.com');   // 業務部員工
        $lin = $this->userByEmail('lin@example.com');     // 業務部主管
        $wang = $this->userByEmail('wang@example.com');   // 財務主管
        $chang = $this->userByEmail('chang@example.com'); // 研發部員工
        $huang = $this->userByEmail('huang@example.com'); // 研發部主管

        // #7 為研發部 92,000 元單據
        $rdOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-007')->firstOrFail();

        // 業務部員工與主管均不可檢視、不可簽核研發部單據
        $this->assertTrue($this->policy->view($chen, $rdOrder)->denied());
        $this->assertTrue($this->policy->view($lin, $rdOrder)->denied());
        $this->assertTrue($this->policy->approve($lin, $rdOrder)->denied());
        $this->assertFalse(PurchaseOrder::query()->visibleTo($chen)->whereKey($rdOrder->id)->exists());
        $this->assertFalse(PurchaseOrder::query()->visibleTo($lin)->whereKey($rdOrder->id)->exists());

        try {
            $this->approvalService->approve($rdOrder, $lin, '跨部門越權簽核');
            $this->fail('跨部門主管簽核應拋出 AuthorizationException。');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 研發部主管與財務主管（路線含財務）可檢視 #7
        $this->assertTrue($this->policy->view($huang, $rdOrder)->allowed());
        $this->assertTrue($this->policy->view($wang, $rdOrder)->allowed());
        $this->assertTrue(PurchaseOrder::query()->visibleTo($wang)->whereKey($rdOrder->id)->exists());

        // 財務主管不可檢視業務部未滿五萬且無 ERP 異常之小額單 #2
        $smallSalesOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-002')->firstOrFail();
        $this->assertTrue($this->policy->view($wang, $smallSalesOrder)->denied());
        $this->assertFalse(PurchaseOrder::query()->visibleTo($wang)->whereKey($smallSalesOrder->id)->exists());

        // 財務主管不開放建立採購單
        $this->assertTrue($this->policy->create($wang)->denied());
        try {
            $this->orderService->createAndSubmit($wang, [
                'title' => '財務主管嘗試建單',
                'items' => [['name' => '測試品項', 'quantity' => 1, 'unit_price' => '1000.00']],
            ]);
            $this->fail('財務主管建單應拋出 AuthorizationException。');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 他人草稿排除測試：張雅婷的草稿僅本人可見，研發部主管與財務主管均不可見
        $draft = PurchaseOrder::query()->create([
            'order_no' => 'PO-202612-999',
            'applicant_id' => $chang->id,
            'department_id' => $chang->department_id,
            'title' => '尚未送出的研發部草稿',
            'total_amount' => '80000.00',
            'attachments_count' => 0,
            'status' => PurchaseOrderStatus::Draft,
            'revision' => 1,
            'approval_route' => ['manager', 'finance'],
        ]);

        $this->assertTrue($this->policy->view($chang, $draft)->allowed());
        $this->assertTrue($this->policy->view($huang, $draft)->denied());
        $this->assertTrue($this->policy->view($wang, $draft)->denied());
        $this->assertFalse(PurchaseOrder::query()->visibleTo($huang)->whereKey($draft->id)->exists());
        $this->assertFalse(PurchaseOrder::query()->visibleTo($wang)->whereKey($draft->id)->exists());
    }

    public function test_reject_resubmit_lifecycle_records_diff_and_preserves_immutable_audit_logs(): void
    {
        $chen = $this->userByEmail('chen@example.com');
        $lin = $this->userByEmail('lin@example.com');

        // #6 為已退回狀態，原金額 96,000（路線 ['manager', 'finance']）
        $rejectedOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-006')->firstOrFail();
        $initialLogCount = $rejectedOrder->approvalLogs()->count();

        // 非原申請人（林志強）不可修改重送
        $this->assertTrue($this->policy->resubmit($lin, $rejectedOrder)->denied());
        try {
            $this->orderService->resubmit($rejectedOrder, $lin, [
                'title' => '越權重送',
                'note' => '嘗試代送',
                'items' => [['name' => '品項', 'quantity' => 1, 'unit_price' => '1000.00']],
            ]);
            $this->fail('非申請人重送應拋出 AuthorizationException。');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 原申請人陳小明修改品項調降金額至 40,000（路線重算為僅 ['manager']）並重送
        $resubmitted = $this->orderService->resubmit($rejectedOrder, $chen, [
            'title' => '台中廠區備援不斷電系統採購（改為精簡方案）',
            'attachments_count' => 3,
            'note' => '依財務建議改採精簡方案並補齊三家報價單。',
            'items' => [
                ['name' => '在線式不斷電系統 UPS 3kVA', 'quantity' => 2, 'unit_price' => '20000.00'],
            ],
        ]);

        $this->assertSame(2, $resubmitted->revision);
        $this->assertSame('40000.00', (string) $resubmitted->total_amount);
        $this->assertSame(['manager'], $resubmitted->approval_route);
        $this->assertSame(PurchaseOrderStatus::PendingManager, $resubmitted->status);
        $this->assertSame($initialLogCount + 1, $resubmitted->approvalLogs()->count());

        $latestLog = $resubmitted->approvalLogs->last();
        $this->assertSame(ApprovalAction::Resubmitted, $latestLog->action);
        $this->assertSame('96000.00', $latestLog->meta['before']['total_amount']);
        $this->assertSame('40000.00', $latestLog->meta['after']['total_amount']);

        // 不可竄改 Audit Log：禁止更新與刪除
        $this->expectException(LogicException::class);
        $latestLog->update(['comment' => '試圖竄改歷史紀錄']);
    }

    public function test_reject_requires_non_empty_reason(): void
    {
        $lin = $this->userByEmail('lin@example.com');
        $order = PurchaseOrder::query()->where('order_no', 'PO-202612-001')->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        $this->approvalService->reject($order, $lin, '   ');
    }

    public function test_erp_webhook_hmac_verification_and_idempotency_under_duplicate_deliveries(): void
    {
        // 使用 #8（已核准但尚未同步成功的單據，目前 0 筆 ErpSynced 紀錄）測試外部 ERP Webhook 回呼
        $order = PurchaseOrder::query()->where('order_no', 'PO-202612-008')->firstOrFail();

        $payload = json_encode([
            'event_id' => 'evt_test_idempotent_001',
            'order_no' => $order->order_no,
            'erp_po_no' => 'ERP-202612-9008',
        ], JSON_UNESCAPED_UNICODE);

        // 1. 錯誤簽章必須回傳 401
        try {
            $this->erpService->handleWebhook((string) $payload, 'bad-hmac-signature');
            $this->fail('無效 HMAC 簽章應拋出 401 HttpException。');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        }

        // 2. 相同 event_id 連續送達三次：僅首次寫入，後兩次冪等略過
        $validSignature = $this->erpService->signPayload((string) $payload);
        $first = $this->erpService->handleWebhook((string) $payload, $validSignature);
        $second = $this->erpService->handleWebhook((string) $payload, $validSignature);
        $third = $this->erpService->handleWebhook((string) $payload, $validSignature);

        $this->assertSame('processed', $first['status']);
        $this->assertFalse($first['idempotent']);
        $this->assertSame('duplicate', $second['status']);
        $this->assertTrue($second['idempotent']);
        $this->assertSame('duplicate', $third['status']);
        $this->assertTrue($third['idempotent']);

        $order->refresh();
        $this->assertSame('ERP-202612-9008', $order->erp_po_no);
        $this->assertSame(ErpSyncStatus::Synced, $order->erp_sync_status);
        $this->assertSame(1, WebhookEvent::query()->where('event_id', 'evt_test_idempotent_001')->count());
        $this->assertSame(
            1,
            ApprovalLog::query()
                ->where('purchase_order_id', $order->id)
                ->where('action', ApprovalAction::ErpSynced->value)
                ->count()
        );
    }

    public function test_finance_can_retry_failed_erp_sync_regardless_of_amount_and_non_finance_gets_403(): void
    {
        $lin = $this->userByEmail('lin@example.com');
        $wang = $this->userByEmail('wang@example.com');

        // #8 為已核准但 ERP 拋轉失敗單
        $failedOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-008')->firstOrFail();

        // 部門主管無權重送 ERP
        $this->assertTrue($this->policy->retryErp($lin, $failedOrder)->denied());
        try {
            $this->erpService->retryFailedSync($failedOrder, $lin);
            $this->fail('非財務主管重送 ERP 應拋出 AuthorizationException。');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        // 財務主管手動重送成功並回寫 ERP 單號
        $syncedOrder = $this->erpService->retryFailedSync($failedOrder, $wang);
        $this->assertSame(ErpSyncStatus::Synced, $syncedOrder->erp_sync_status);
        $this->assertNotNull($syncedOrder->erp_po_no);
        $this->assertNull($syncedOrder->erp_last_error);

        // 已同步單據再次重送應回傳 409 Conflict
        try {
            $this->erpService->retryFailedSync($syncedOrder, $wang);
            $this->fail('已同步單據重複呼叫 erp-retry 應拋出 409 HttpException。');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_demo_reset_command_restores_eight_scenario_orders_and_rules(): void
    {
        // 先新增一筆額外測試單，確認執行 demo:reset 後會被清除並還原回乾淨八筆
        $chen = $this->userByEmail('chen@example.com');
        $this->orderService->createAndSubmit($chen, [
            'title' => '待重置清除的暫時測試單',
            'items' => [['name' => '暫時品項', 'quantity' => 1, 'unit_price' => '1000.00']],
        ]);
        $this->assertSame(9, PurchaseOrder::query()->count());

        $this->artisan('demo:reset')->assertSuccessful();

        $this->assertSame(3, Department::query()->count());
        $this->assertSame(5, User::query()->count());
        $this->assertSame(2, ApprovalRule::query()->count());
        $this->assertSame(8, PurchaseOrder::query()->count());
        $this->assertSame(2, WebhookEvent::query()->count());
    }
}
