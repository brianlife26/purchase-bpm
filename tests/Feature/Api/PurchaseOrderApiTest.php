<?php

namespace Tests\Feature\Api;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 對外 RESTful API（/api/v1/purchase-orders/*）完整整合測試。
 * 涵蓋 200／201／401／403／409／422、BCMath 改價防護、游標分頁、SoD 與跨部門 IDOR 防護。
 */
class PurchaseOrderApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $order = PurchaseOrder::query()->firstOrFail();

        $this->getJson('/api/v1/purchase-orders')->assertUnauthorized();
        $this->getJson("/api/v1/purchase-orders/{$order->id}")->assertUnauthorized();
        $this->postJson('/api/v1/purchase-orders', [])->assertUnauthorized();
        $this->postJson("/api/v1/purchase-orders/{$order->id}/approve")->assertUnauthorized();
        $this->postJson("/api/v1/purchase-orders/{$order->id}/reject", ['reason' => 'test'])->assertUnauthorized();
        $this->putJson("/api/v1/purchase-orders/{$order->id}/resubmit", [])->assertUnauthorized();
        $this->postJson("/api/v1/purchase-orders/{$order->id}/erp-retry")->assertUnauthorized();
    }

    public function test_index_supports_role_scoping_filters_and_cursor_pagination(): void
    {
        $chen = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $lin = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $wang = User::query()->where('email', 'wang@example.com')->firstOrFail();

        // 1. 一般員工僅見本人單據，且不應看到研發部跨部門單 #7
        Sanctum::actingAs($chen);
        $empResponse = $this->getJson('/api/v1/purchase-orders?per_page=20')
            ->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta']);

        $empApplicantIds = collect($empResponse->json('data'))->pluck('applicant.id')->unique()->all();
        $this->assertSame([$chen->id], $empApplicantIds);

        // 2. 部門主管林志強支援狀態篩選、關鍵字搜尋與游標分頁，且看不到研發部單 #7
        Sanctum::actingAs($lin);
        $firstPage = $this->getJson('/api/v1/purchase-orders?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $nextCursor = $firstPage->json('meta.next_cursor');
        $this->assertNotEmpty($nextCursor);

        $secondPage = $this->getJson('/api/v1/purchase-orders?per_page=2&cursor='.urlencode((string) $nextCursor))
            ->assertOk();

        $firstIds = collect($firstPage->json('data'))->pluck('id')->all();
        $secondIds = collect($secondPage->json('data'))->pluck('id')->all();
        $this->assertSame([], array_intersect($firstIds, $secondIds));

        $rdOrder = PurchaseOrder::query()->where('department_id', '!=', $lin->department_id)->firstOrFail();
        $allManagerOrderIds = collect($this->getJson('/api/v1/purchase-orders?per_page=50')->json('data'))
            ->pluck('id')
            ->all();
        $this->assertNotContains($rdOrder->id, $allManagerOrderIds);

        // 狀態篩選
        $filtered = $this->getJson('/api/v1/purchase-orders?status=pending_manager')
            ->assertOk();
        $this->assertTrue(
            collect($filtered->json('data'))->every(fn (array $row): bool => $row['status'] === 'pending_manager')
        );

        // 3. 財務主管可見 ERP 拋轉失敗單（不分金額）
        $erpFailedOrder = PurchaseOrder::query()
            ->where('erp_sync_status', ErpSyncStatus::Failed->value)
            ->firstOrFail();

        Sanctum::actingAs($wang);
        $financeOrderIds = collect($this->getJson('/api/v1/purchase-orders?per_page=50')->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertContains($erpFailedOrder->id, $financeOrderIds);
    }

    public function test_store_ignores_tampered_frontend_total_and_finance_cannot_create(): void
    {
        $chen = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $wang = User::query()->where('email', 'wang@example.com')->firstOrFail();

        // 1. 員工建單並試圖竄改前端 total_amount 與 subtotal，後端必須以 BCMath 重算並自動加簽財務
        Sanctum::actingAs($chen);
        $response = $this->postJson('/api/v1/purchase-orders', [
            'title' => 'AI 壓測伺服器與高速硬碟採購',
            'attachments_count' => 2,
            'total_amount' => '100.00',
            'subtotal' => '100.00',
            'items' => [
                [
                    'name' => '企業級 NVMe SSD 2TB',
                    'quantity' => 4,
                    'unit_price' => '15000.00',
                    'subtotal' => '100.00',
                ],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.total_amount', '60000.00')
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingManager->value)
            ->assertJsonPath('data.approval_route', ['manager', 'finance'])
            ->assertJsonPath('data.items.0.subtotal', '60000.00');

        // 2. 缺必填欄位與負單價回傳 422
        $this->postJson('/api/v1/purchase-orders', [
            'title' => '',
            'items' => [
                ['name' => '異常品項', 'quantity' => 0, 'unit_price' => -50],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'items.0.quantity', 'items.0.unit_price']);

        // 3. 財務主管不開放建單，回傳 403
        Sanctum::actingAs($wang);
        $this->postJson('/api/v1/purchase-orders', [
            'title' => '財務主管嘗試建單',
            'items' => [
                ['name' => '印表機碳粉', 'quantity' => 1, 'unit_price' => '3000.00'],
            ],
        ])->assertForbidden();
    }

    public function test_show_enforces_cross_department_idor_and_draft_isolation(): void
    {
        $chen = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $lin = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $chang = User::query()->where('email', 'chang@example.com')->firstOrFail();

        $rdOrder = PurchaseOrder::query()
            ->where('applicant_id', $chang->id)
            ->firstOrFail();

        $salesOrder = PurchaseOrder::query()
            ->where('applicant_id', $chen->id)
            ->where('status', '!=', PurchaseOrderStatus::Draft->value)
            ->firstOrFail();

        // 業務部主管越權查看研發部單據 -> 403
        Sanctum::actingAs($lin);
        $this->getJson("/api/v1/purchase-orders/{$rdOrder->id}")->assertForbidden();

        // 業務部主管查看本部門單據 -> 200 且含明細與簽核紀錄
        $this->getJson("/api/v1/purchase-orders/{$salesOrder->id}")
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'order_no',
                    'total_amount',
                    'approval_route',
                    'items',
                    'approval_logs',
                ],
            ]);

        // 他人草稿隔離 -> 403
        $draftOrder = PurchaseOrder::query()->create([
            'order_no' => 'PO-202612-999',
            'applicant_id' => $chen->id,
            'department_id' => $chen->department_id,
            'title' => '陳小明私人草稿單',
            'total_amount' => '12000.00',
            'attachments_count' => 0,
            'status' => PurchaseOrderStatus::Draft,
            'revision' => 1,
            'approval_route' => ['manager'],
        ]);

        $this->getJson("/api/v1/purchase-orders/{$draftOrder->id}")->assertForbidden();

        Sanctum::actingAs($chen);
        $this->getJson("/api/v1/purchase-orders/{$draftOrder->id}")->assertOk();
    }

    public function test_approve_handles_flow_sod_403_and_double_click_409(): void
    {
        $chen = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $lin = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $wang = User::query()->where('email', 'wang@example.com')->firstOrFail();

        // 建立一張滿五萬的兩關單
        Sanctum::actingAs($chen);
        $orderId = $this->postJson('/api/v1/purchase-orders', [
            'title' => '專案繪圖工作站採購',
            'items' => [
                ['name' => '工作站主機', 'quantity' => 1, 'unit_price' => '75000.00'],
            ],
        ])->assertCreated()->json('data.id');

        // 申請人自審 -> 403
        $this->postJson("/api/v1/purchase-orders/{$orderId}/approve")->assertForbidden();

        // 部門主管核准 -> 200 推進到 pending_finance
        Sanctum::actingAs($lin);
        $this->postJson("/api/v1/purchase-orders/{$orderId}/approve", [
            'comment' => '初審同意，送交財務複審',
        ])->assertOk()
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingFinance->value);

        // 部門主管連點第二次核准 -> 409 Conflict
        $this->postJson("/api/v1/purchase-orders/{$orderId}/approve")
            ->assertConflict();

        // 財務主管核准結案 -> 200 且 afterCommit 自動拋轉成功回寫 ERP 單號
        Sanctum::actingAs($wang);
        $finalResponse = $this->postJson("/api/v1/purchase-orders/{$orderId}/approve", [
            'comment' => '複審通過，准予採購',
        ])->assertOk()
            ->assertJsonPath('data.status', PurchaseOrderStatus::Approved->value)
            ->assertJsonPath('data.erp_sync_status', ErpSyncStatus::Synced->value);

        $this->assertNotEmpty($finalResponse->json('data.erp_po_no'));

        // 財務主管連點第二次核准已結案單 -> 409 Conflict
        $this->postJson("/api/v1/purchase-orders/{$orderId}/approve")
            ->assertConflict();
    }

    public function test_reject_requires_reason_422_and_resubmit_updates_revision(): void
    {
        $chen = User::query()->where('email', 'chen@example.com')->firstOrFail();
        $lin = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $huang = User::query()->where('email', 'huang@example.com')->firstOrFail();

        Sanctum::actingAs($chen);
        $orderId = $this->postJson('/api/v1/purchase-orders', [
            'title' => '行銷活動顯示器採購',
            'items' => [
                ['name' => '4K 商用螢幕', 'quantity' => 2, 'unit_price' => '30000.00'],
            ],
        ])->assertCreated()->json('data.id');

        // 員工無權退回 -> 403；跨部門主管無權退回 -> 403
        $this->postJson("/api/v1/purchase-orders/{$orderId}/reject", ['reason' => '自退'])
            ->assertForbidden();

        Sanctum::actingAs($huang);
        $this->postJson("/api/v1/purchase-orders/{$orderId}/reject", ['reason' => '跨部門越權'])
            ->assertForbidden();

        // 部門主管退回但未填原因 -> 422
        Sanctum::actingAs($lin);
        $this->postJson("/api/v1/purchase-orders/{$orderId}/reject", ['reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);

        // 部門主管填寫原因退回 -> 200
        $this->postJson("/api/v1/purchase-orders/{$orderId}/reject", [
            'reason' => '請改採購單價較低機型以控制預算在五萬元內',
        ])->assertOk()
            ->assertJsonPath('data.status', PurchaseOrderStatus::Rejected->value);

        // 非原申請人呼叫重送 -> 403
        $this->putJson("/api/v1/purchase-orders/{$orderId}/resubmit", [
            'title' => '主管擅自重送',
            'note' => '測試',
            'items' => [
                ['name' => '4K 螢幕', 'quantity' => 1, 'unit_price' => '20000.00'],
            ],
        ])->assertForbidden();

        // 原申請人重送但缺少修改說明 -> 422
        Sanctum::actingAs($chen);
        $this->putJson("/api/v1/purchase-orders/{$orderId}/resubmit", [
            'title' => '行銷活動顯示器採購（調整規格）',
            'note' => '',
            'items' => [
                ['name' => '2K 商用螢幕', 'quantity' => 2, 'unit_price' => '18000.00'],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['note']);

        // 原申請人重送成功 -> 200、版次升為 2、重算為 36,000（僅需部門主管）
        $this->putJson("/api/v1/purchase-orders/{$orderId}/resubmit", [
            'title' => '行銷活動顯示器採購（調整規格）',
            'attachments_count' => 2,
            'note' => '已依主管建議改選 2K 機型，總額降為三萬六千元',
            'total_amount' => '1.00',
            'items' => [
                ['name' => '2K 商用螢幕', 'quantity' => 2, 'unit_price' => '18000.00'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.total_amount', '36000.00')
            ->assertJsonPath('data.approval_route', ['manager'])
            ->assertJsonPath('data.status', PurchaseOrderStatus::PendingManager->value);

        // 已非退回狀態再次呼叫重送 -> 409 Conflict
        $this->putJson("/api/v1/purchase-orders/{$orderId}/resubmit", [
            'title' => '重複送出測試',
            'note' => '測試狀態鎖定',
            'items' => [
                ['name' => '2K 商用螢幕', 'quantity' => 1, 'unit_price' => '18000.00'],
            ],
        ])->assertConflict();
    }

    public function test_erp_retry_requires_finance_role_403_and_failed_status_409(): void
    {
        $lin = User::query()->where('email', 'lin@example.com')->firstOrFail();
        $wang = User::query()->where('email', 'wang@example.com')->firstOrFail();

        $failedOrder = PurchaseOrder::query()
            ->where('erp_sync_status', ErpSyncStatus::Failed->value)
            ->firstOrFail();

        // 非財務主管呼叫 erp-retry -> 403
        Sanctum::actingAs($lin);
        $this->postJson("/api/v1/purchase-orders/{$failedOrder->id}/erp-retry")
            ->assertForbidden();

        // 財務主管手動重送 -> 200 並成功同步回寫 ERP 單號
        Sanctum::actingAs($wang);
        $retryResponse = $this->postJson("/api/v1/purchase-orders/{$failedOrder->id}/erp-retry")
            ->assertOk()
            ->assertJsonPath('data.erp_sync_status', ErpSyncStatus::Synced->value);

        $this->assertNotEmpty($retryResponse->json('data.erp_po_no'));

        // 已同步完成的單據再次重送 -> 409 Conflict
        $this->postJson("/api/v1/purchase-orders/{$failedOrder->id}/erp-retry")
            ->assertConflict();
    }
}
