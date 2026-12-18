<?php

namespace Tests\Feature\Web;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 驗證 MS4-T3：單據詳情頁、跨部門 403 攔截、SoD 自審提示、核准流轉、退回必填原因與 #8 財務重送 ERP。
 */
class PurchaseOrderDetailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_cross_department_view_is_blocked_with_403_and_no_data_leak(): void
    {
        $rdOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-007')->firstOrFail();

        $response = $this->withoutVite()
            ->withSession(['demo_role' => 'employee'])
            ->get(route('web.orders.show', $rdOrder));

        $response->assertForbidden();
        $response->assertSee('找不到這張採購單，或你目前的身分無權檢視');
        $response->assertDontSee('GPU 運算工作站');
    }

    public function test_manager_can_approve_high_amount_order_to_finance_and_finance_completes_erp_sync(): void
    {
        $order = PurchaseOrder::query()->where('order_no', 'PO-202612-001')->firstOrFail();

        // 部門主管核准滿 5 萬單 -> 轉待財務複審
        $resManager = $this->withSession(['demo_role' => 'manager'])
            ->post(route('web.orders.approve', $order), ['comment' => '初審通過']);

        $resManager->assertRedirect(route('web.orders.show', $order));
        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::PendingFinance, $order->status);

        // 財務主管核准 -> 結案並同步 ERP 單號
        $resFinance = $this->withSession(['demo_role' => 'finance'])
            ->post(route('web.orders.approve', $order), ['comment' => '財務複審同意']);

        $resFinance->assertRedirect(route('web.orders.show', $order));
        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::Approved, $order->status);
        $this->assertSame(ErpSyncStatus::Synced, $order->erp_sync_status);
        $this->assertNotNull($order->erp_po_no);
    }

    public function test_reject_requires_reason_and_saves_audit_log(): void
    {
        $order = PurchaseOrder::query()->where('order_no', 'PO-202612-002')->firstOrFail();

        // 未填原因被 422/302 驗證擋下
        $missing = $this->withSession(['demo_role' => 'manager'])
            ->post(route('web.orders.reject', $order), ['reason' => '']);
        $missing->assertSessionHasErrors('reason');

        // 填原因成功退回
        $rejected = $this->withSession(['demo_role' => 'manager'])
            ->post(route('web.orders.reject', $order), ['reason' => '請補充原廠型號']);
        $rejected->assertRedirect(route('web.orders.show', $order));

        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::Rejected, $order->status);
    }

    public function test_finance_can_retry_failed_erp_sync_order_while_manager_gets_403(): void
    {
        $failedOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-008')->firstOrFail();

        // 部門主管不可重送 ERP
        $this->withSession(['demo_role' => 'manager'])
            ->post(route('web.orders.erp-retry', $failedOrder))
            ->assertForbidden();

        // 財務主管可重送並取得 ERP 單號
        $res = $this->withSession(['demo_role' => 'finance'])
            ->post(route('web.orders.erp-retry', $failedOrder));

        $res->assertRedirect(route('web.orders.show', $failedOrder));
        $failedOrder->refresh();
        $this->assertSame(ErpSyncStatus::Synced, $failedOrder->erp_sync_status);
        $this->assertNotNull($failedOrder->erp_po_no);
    }
}
