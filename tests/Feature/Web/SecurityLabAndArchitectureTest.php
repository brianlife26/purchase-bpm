<?php

namespace Tests\Feature\Web;

use App\Models\PurchaseOrder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 驗證 MS4-T5：系統防護演練頁（四項防禦實打後端且不污染範例資料）與系統架構暨十二項品質清單頁。
 */
class SecurityLabAndArchitectureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_security_lab_page_renders_four_scenarios(): void
    {
        $response = $this->withoutVite()->get(route('web.security-lab.index'));

        $response->assertOk();
        $response->assertSee('系統防護與異常演練中心');
        $response->assertSee('防範金額被惡意竄改');
        $response->assertSee('防止連點重複核准');
        $response->assertSee('防止 ERP 網路不穩重複入帳');
        $response->assertSee('防止跨部門偷看他人單據');
    }

    public function test_security_lab_four_endpoints_execute_real_backend_defenses_without_mutating_demo_data(): void
    {
        $initialCount = PurchaseOrder::query()->count();

        // 1. 改價攔截
        $tamper = $this->postJson(route('web.security-lab.run', 'tamper'));
        $tamper->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('data.server_recalculated_total', '68000.00')
            ->assertJsonPath('data.requires_finance_approval', true);

        // 2. 連點核准 409
        $race = $this->postJson(route('web.security-lab.run', 'race'));
        $race->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('data.second_http_status', 409)
            ->assertJsonPath('data.added_logs', 1);

        // 3. 重複 Webhook 3 次僅入帳 1 次
        $webhook = $this->postJson(route('web.security-lab.run', 'webhook'));
        $webhook->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('data.added_logs', 1)
            ->assertJsonPath('data.results.0.status', 'processed')
            ->assertJsonPath('data.results.1.status', 'duplicate')
            ->assertJsonPath('data.results.2.status', 'duplicate');

        // 4. 跨部門 IDOR 403
        $idor = $this->postJson(route('web.security-lab.run', 'idor'));
        $idor->assertOk()
            ->assertJsonPath('passed', true)
            ->assertJsonPath('data.http_status', 403)
            ->assertJsonPath('data.data_leaked', false);

        // 確認沙盒回滾後範例資料筆數完全未被污染
        $this->assertSame($initialCount, PurchaseOrder::query()->count());
    }

    public function test_architecture_page_renders_core_tables_decisions_and_12_gates(): void
    {
        $response = $this->withoutVite()->get(route('web.architecture.index'));

        $response->assertOk();
        $response->assertSee('系統架構與規格總覽');
        $response->assertSee('7 張核心資料表設計');
        $response->assertSee('approval_rules');
        $response->assertSee('上線品質與資安檢查清單（12 項硬閘門）');
        $response->assertSee('12. 完整文件與人工核准');
    }
}
