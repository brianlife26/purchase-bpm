<?php

namespace Tests\Feature\Web;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 驗證 MS4-T2：採購列表頁 KPI、搜尋、快篩、財務空狀態隱藏建單與底部即時 SQL 效能條。
 */
class PurchaseOrderDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_dashboard_displays_kpis_erp_failed_notice_and_sql_telemetry(): void
    {
        $response = $this->withoutVite()->get('/');

        $response->assertOk();
        // 業務部主管可見 7 筆（排除研發部 #7），待其簽核為 #1 (85,000) 與 #2 (12,500) = 97,500
        $response->assertSee('NT$ 97,500');
        $response->assertSee('另有 1 張已核准，但拋轉入 ERP 系統失敗，待財務主管重新送出');
        $response->assertSee('拋轉失敗・待財務主管重新送出');
        // 底部 SQL 效能條
        $response->assertSee('SQL 效能實測');
        $response->assertSee('idx_dept_status_created');
        $response->assertSee('展開 10 萬筆 EXPLAIN 對比');
    }

    public function test_dashboard_filter_and_search_work_correctly(): void
    {
        // 篩選待我簽核（部門主管只應看到 #1 與 #2，看不到 #3 主管自提單與 #4 已結案單）
        $mine = $this->withoutVite()->get('/?filter=mine');
        $mine->assertOk();
        $mine->assertSee('PO-202612-001');
        $mine->assertSee('PO-202612-002');
        $mine->assertDontSee('PO-202612-003');
        $mine->assertDontSee('PO-202612-004');

        // 關鍵字搜尋
        $search = $this->withoutVite()->get('/?q=投影機');
        $search->assertOk();
        $search->assertSee('PO-202612-001');
        $search->assertDontSee('PO-202612-002');
    }

    public function test_finance_empty_state_hides_create_order_button(): void
    {
        $response = $this->withoutVite()
            ->withSession(['demo_role' => 'finance'])
            ->get('/?q=絕對查不到的關鍵字xyz');

        $response->assertOk();
        $response->assertSee('目前篩選條件下沒有符合的採購單');
        $response->assertSee('顯示全部單據');
        // 財務主管連空狀態與側欄都不能看到新增採購單入口
        $response->assertDontSee('＋ 新增採購單');
        $response->assertDontSee('新增採購申請單');
    }
}
