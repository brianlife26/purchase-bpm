<?php

namespace Tests\Feature\Web;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 驗證 MS4-T4：新增採購單、無視前端總額重算、財務主管禁止建單，以及退回修改重送（?edit=ID、修改說明必填）。
 */
class PurchaseOrderCreateResubmitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_employee_can_create_order_and_server_recalculates_total_ignoring_tampered_total(): void
    {
        $createPage = $this->withoutVite()
            ->withSession(['demo_role' => 'employee'])
            ->get(route('web.orders.create'));

        $createPage->assertOk();
        $createPage->assertSee('帶入範例品項（NT$ 68,000）');

        // 刻意夾帶偽造 total_amount=1.00，驗證後端 BCMath 重算回 68000.00 並鎖定兩關路線
        $response = $this->withSession(['demo_role' => 'employee'])
            ->post(route('web.orders.store'), [
                'title' => '產線工業電腦與條碼掃描器採購',
                'attachments_count' => 3,
                'total_amount' => '1.00',
                'items' => [
                    ['name' => '無風扇工業電腦 IPC-500', 'quantity' => 2, 'unit_price' => 26000],
                    ['name' => '無線二維條碼掃描槍', 'quantity' => 4, 'unit_price' => 4000],
                ],
            ]);

        $order = PurchaseOrder::query()->where('title', '產線工業電腦與條碼掃描器採購')->firstOrFail();
        $response->assertRedirect(route('web.orders.show', $order));
        $this->assertSame('68000.00', (string) $order->total_amount);
        $this->assertSame(['manager', 'finance'], $order->approval_route);
        $this->assertSame(PurchaseOrderStatus::PendingManager, $order->status);
    }

    public function test_finance_cannot_create_order_via_page_or_post(): void
    {
        $page = $this->withoutVite()
            ->withSession(['demo_role' => 'finance'])
            ->get(route('web.orders.create'));

        $page->assertOk();
        $page->assertSee('財務主管不開放自行建單');

        $post = $this->withSession(['demo_role' => 'finance'])
            ->post(route('web.orders.store'), [
                'title' => '不應成立的財務單',
                'attachments_count' => 1,
                'items' => [
                    ['name' => '耗材', 'quantity' => 1, 'unit_price' => 1000],
                ],
            ]);

        $post->assertForbidden();
    }

    public function test_applicant_can_resubmit_rejected_order_with_required_note(): void
    {
        // PO-202612-006 為陳小明被退回之單據
        $rejectedOrder = PurchaseOrder::query()->where('order_no', 'PO-202612-006')->firstOrFail();

        // 非申請人（部門主管）開啟 ?edit 應看到權限攔截提示
        $managerEdit = $this->withoutVite()
            ->withSession(['demo_role' => 'manager'])
            ->get(route('web.orders.create', ['edit' => $rejectedOrder->id]));
        $managerEdit->assertOk();
        $managerEdit->assertSee('無法修改這張單據');

        // 申請人開啟 ?edit 看到退回原因與修改說明欄
        $employeeEdit = $this->withoutVite()
            ->withSession(['demo_role' => 'employee'])
            ->get(route('web.orders.create', ['edit' => $rejectedOrder->id]));
        $employeeEdit->assertOk();
        $employeeEdit->assertSee("修改並重新送審 {$rejectedOrder->order_no}");
        $employeeEdit->assertSee('退回原因');

        // 缺修改說明應驗證失敗
        $missingNote = $this->withSession(['demo_role' => 'employee'])
            ->put(route('web.orders.resubmit', $rejectedOrder), [
                'title' => $rejectedOrder->title,
                'attachments_count' => 3,
                'note' => '',
                'items' => [
                    ['name' => '備援伺服器', 'quantity' => 1, 'unit_price' => 40000],
                ],
            ]);
        $missingNote->assertSessionHasErrors('note');

        // 填寫修改說明重送成功，金額降至未滿 5 萬且版次加一
        $resubmit = $this->withSession(['demo_role' => 'employee'])
            ->put(route('web.orders.resubmit', $rejectedOrder), [
                'title' => $rejectedOrder->title,
                'attachments_count' => 3,
                'note' => '已調整採購規格並補附第三家廠商報價單',
                'items' => [
                    ['name' => '精簡版備援伺服器', 'quantity' => 1, 'unit_price' => 42000],
                ],
            ]);

        $resubmit->assertRedirect(route('web.orders.show', $rejectedOrder));
        $rejectedOrder->refresh();
        $this->assertSame(2, $rejectedOrder->revision);
        $this->assertSame('42000.00', (string) $rejectedOrder->total_amount);
        $this->assertSame(PurchaseOrderStatus::PendingManager, $rejectedOrder->status);
        $this->assertSame(['manager'], $rejectedOrder->approval_route);
    }
}
