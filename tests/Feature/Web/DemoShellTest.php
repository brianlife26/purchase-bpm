<?php

namespace Tests\Feature\Web;

use App\Models\PurchaseOrder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 驗證 MS4-T1：抹茶霧灰雙欄 Layout、頁頂三角色切換（回列表並依權限過濾）、財務隱藏建單入口與重置範例資料。
 */
class DemoShellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_dashboard_renders_sage_dual_column_shell_with_default_manager_role(): void
    {
        $response = $this->withoutVite()->get('/');

        $response->assertOk();
        $response->assertSee('data-theme="sage"', false);
        $response->assertSee('Purchase BPM');
        $response->assertSee('林志強');
        $response->assertSee('PO-202612-001');
        // 業務部主管不可看到研發部單據 PO-202612-007
        $response->assertDontSee('PO-202612-007');
        // 部門主管可以看到新增採購單入口
        $response->assertSee('新增採購申請單');
    }

    public function test_switching_role_redirects_to_dashboard_and_filters_orders_by_policy(): void
    {
        // 切換為財務主管
        $switchFinance = $this->post('/demo/switch-role', ['role' => 'finance']);
        $switchFinance->assertRedirect(route('web.orders.index'));

        $financePage = $this->withoutVite()->get('/');
        $financePage->assertOk();
        $financePage->assertSee('王美玲');
        // 財務主管可見跨部門達門檻單 PO-202612-007 與拋轉失敗單 PO-202612-008
        $financePage->assertSee('PO-202612-007');
        $financePage->assertSee('PO-202612-008');
        // 財務主管全站隱藏建單入口
        $financePage->assertDontSee('新增採購申請單');
        $financePage->assertDontSee('＋ 新增採購單');

        // 切換為一般員工
        $switchEmployee = $this->post('/demo/switch-role', ['role' => 'employee']);
        $switchEmployee->assertRedirect(route('web.orders.index'));

        $employeePage = $this->withoutVite()->get('/');
        $employeePage->assertOk();
        $employeePage->assertSee('陳小明');
        $employeePage->assertSee('PO-202612-001');
        // 一般員工看不到主管自提單 PO-202612-003 與研發部單 PO-202612-007
        $employeePage->assertDontSee('PO-202612-003');
        $employeePage->assertDontSee('PO-202612-007');
    }

    public function test_demo_reset_restores_eight_default_orders(): void
    {
        // 先刪掉一筆訂單模擬操作過後的髒資料
        PurchaseOrder::query()->where('order_no', 'PO-202612-002')->delete();
        $this->assertSame(7, PurchaseOrder::query()->count());

        $response = $this->post('/demo/reset');
        $response->assertRedirect(route('web.orders.index'));
        $response->assertSessionHas('toast');

        $this->assertSame(8, PurchaseOrder::query()->count());
        $this->assertDatabaseHas('purchase_orders', ['order_no' => 'PO-202612-002']);
    }
}
