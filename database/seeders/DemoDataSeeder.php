<?php

namespace Database\Seeders;

use App\Enums\ApprovalAction;
use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\ApprovalLog;
use App\Models\ApprovalRule;
use App\Models\Department;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\WebhookEvent;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * 展示環境範例資料 Seeder。
 * 建立部門、角色帳號、核決權限規則表與涵蓋完整簽核／跨部門／ERP 異常情境的八筆採購範例單。
 */
class DemoDataSeeder extends Seeder
{
    /**
     * 寫入展示環境基礎與劇本資料。
     */
    public function run(): void
    {
        // 1. 建立三個核心部門
        $salesDept = Department::query()->updateOrCreate(
            ['code' => 'SALES'],
            ['name' => '業務部']
        );
        $rdDept = Department::query()->updateOrCreate(
            ['code' => 'RD'],
            ['name' => '研發部']
        );
        $finDept = Department::query()->updateOrCreate(
            ['code' => 'FIN'],
            ['name' => '財務部']
        );

        $defaultPassword = Hash::make('Demo1234!');

        // 2. 建立展示角色帳號（含研發部員工與主管供跨部門隔離驗證）
        $chen = User::query()->updateOrCreate(
            ['email' => 'chen@example.com'],
            [
                'department_id' => $salesDept->id,
                'name' => '陳小明',
                'role' => UserRole::Employee,
                'password' => $defaultPassword,
            ]
        );

        $lin = User::query()->updateOrCreate(
            ['email' => 'lin@example.com'],
            [
                'department_id' => $salesDept->id,
                'name' => '林志強',
                'role' => UserRole::Manager,
                'password' => $defaultPassword,
            ]
        );

        $wang = User::query()->updateOrCreate(
            ['email' => 'wang@example.com'],
            [
                'department_id' => $finDept->id,
                'name' => '王美玲',
                'role' => UserRole::Finance,
                'password' => $defaultPassword,
            ]
        );

        $chang = User::query()->updateOrCreate(
            ['email' => 'chang@example.com'],
            [
                'department_id' => $rdDept->id,
                'name' => '張雅婷',
                'role' => UserRole::Employee,
                'password' => $defaultPassword,
            ]
        );

        User::query()->updateOrCreate(
            ['email' => 'huang@example.com'],
            [
                'department_id' => $rdDept->id,
                'name' => '黃建國',
                'role' => UserRole::Manager,
                'password' => $defaultPassword,
            ]
        );

        // 3. 建立核決權限規則表（未滿 50,000 僅需部門主管，達 50,000 加簽財務主管）
        ApprovalRule::query()->updateOrCreate(
            ['step_order' => 1],
            [
                'approver_role' => UserRole::Manager,
                'min_amount' => '0.00',
                'is_active' => true,
                'updated_by' => $wang->id,
            ]
        );

        ApprovalRule::query()->updateOrCreate(
            ['step_order' => 2],
            [
                'approver_role' => UserRole::Finance,
                'min_amount' => '50000.00',
                'is_active' => true,
                'updated_by' => $wang->id,
            ]
        );

        // 4. 建立八筆展示劇本採購單
        $scenarios = [
            // #1：滿五萬，待部門主管初審，核准後將自動轉給財務主管
            [
                'order_no' => 'PO-202612-001',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '業務部專案筆電與行動投影機採購',
                'attachments_count' => 3,
                'status' => PurchaseOrderStatus::PendingManager,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value, UserRole::Finance->value],
                'erp_po_no' => null,
                'erp_sync_status' => null,
                'erp_attempts' => 0,
                'erp_last_error' => null,
                'created_at' => '2026-12-16 09:15:00',
                'items' => [
                    ['name' => '商務輕薄筆電 14 吋（32GB / 1TB）', 'quantity' => 2, 'unit_price' => '35000.00'],
                    ['name' => '高流明簡報投影機（含無線模組）', 'quantity' => 1, 'unit_price' => '15000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '已檢附三家廠商報價單，供 Q1 客戶簡報使用。',
                        'meta' => ['route' => ['manager', 'finance']],
                        'created_at' => '2026-12-16 09:15:00',
                    ],
                ],
            ],

            // #2：未滿五萬，部門主管核准即結案並觸發 ERP 拋轉
            [
                'order_no' => 'PO-202612-002',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '業務部雷射印表機碳粉匣補充',
                'attachments_count' => 1,
                'status' => PurchaseOrderStatus::PendingManager,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value],
                'erp_po_no' => null,
                'erp_sync_status' => null,
                'erp_attempts' => 0,
                'erp_last_error' => null,
                'created_at' => '2026-12-16 10:05:00',
                'items' => [
                    ['name' => '原廠黑色高容量碳粉匣', 'quantity' => 5, 'unit_price' => '2500.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '日常辦公耗材補貨（未滿 NT$ 50,000，部門主管核准即結案）。',
                        'meta' => ['route' => ['manager']],
                        'created_at' => '2026-12-16 10:05:00',
                    ],
                ],
            ],

            // #3：部門主管自提，依職責分離（SoD）自動跳過部門主管關直送財務主管
            [
                'order_no' => 'PO-202612-003',
                'applicant' => $lin,
                'department' => $salesDept,
                'title' => '企業級 CRM 客戶數據同步模組年度授權',
                'attachments_count' => 3,
                'status' => PurchaseOrderStatus::PendingFinance,
                'revision' => 1,
                'approval_route' => [UserRole::Finance->value],
                'erp_po_no' => null,
                'erp_sync_status' => null,
                'erp_attempts' => 0,
                'erp_last_error' => null,
                'created_at' => '2026-12-15 16:40:00',
                'items' => [
                    ['name' => 'ERP / CRM 雙向 API 企業年度授權', 'quantity' => 1, 'unit_price' => '120000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::SubmittedSodSkipped,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingFinance->value,
                        'revision' => 1,
                        'comment' => '申請人是部門主管，不能自己核准，系統直接轉給財務複審（SoD）。',
                        'meta' => ['route' => ['finance'], 'sod_skipped' => true],
                        'created_at' => '2026-12-15 16:40:00',
                    ],
                ],
            ],

            // #4：小額單已核准結案且 ERP 拋轉成功
            [
                'order_no' => 'PO-202612-004',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '會議室 4K 視訊會議麥克風系統',
                'attachments_count' => 2,
                'status' => PurchaseOrderStatus::Approved,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value],
                'erp_po_no' => 'ERP-202612-8801',
                'erp_sync_status' => ErpSyncStatus::Synced,
                'erp_attempts' => 1,
                'erp_last_error' => null,
                'created_at' => '2026-12-14 11:20:00',
                'items' => [
                    ['name' => '全向性會議收音主機', 'quantity' => 2, 'unit_price' => '18000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '遠端客戶會議音訊升級。',
                        'meta' => ['route' => ['manager']],
                        'created_at' => '2026-12-14 11:20:00',
                    ],
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::ApprovedFinal,
                        'from_status' => PurchaseOrderStatus::PendingManager->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '符合預算，同意採購。',
                        'meta' => null,
                        'created_at' => '2026-12-14 14:05:00',
                    ],
                    [
                        'actor_id' => null,
                        'actor_role' => 'system',
                        'action' => ApprovalAction::ErpSynced,
                        'from_status' => PurchaseOrderStatus::Approved->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '回傳 ERP 單號 ERP-202612-8801，重複通知只記一次（HMAC 驗簽・冪等事件 evt_erp_8801）。',
                        'meta' => ['event_id' => 'evt_erp_8801', 'erp_po_no' => 'ERP-202612-8801'],
                        'created_at' => '2026-12-14 14:05:10',
                    ],
                ],
                'webhook_event' => [
                    'event_id' => 'evt_erp_8801',
                    'event_type' => 'erp.po.synced',
                    'processed_at' => '2026-12-14 14:05:10',
                ],
            ],

            // #5：完整走完「退回 → 修改重送（第 2 版）→ 核准結案 → ERP 同步」閉環
            [
                'order_no' => 'PO-202612-005',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '倉儲條碼標籤機與專用碳帶採購',
                'attachments_count' => 2,
                'status' => PurchaseOrderStatus::Approved,
                'revision' => 2,
                'approval_route' => [UserRole::Manager->value],
                'erp_po_no' => 'ERP-202612-8805',
                'erp_sync_status' => ErpSyncStatus::Synced,
                'erp_attempts' => 1,
                'erp_last_error' => null,
                'created_at' => '2026-12-13 10:10:00',
                'items' => [
                    ['name' => '工業級條碼標籤印表機', 'quantity' => 2, 'unit_price' => '18500.00'],
                    ['name' => '耐熱樹脂碳帶（10 捲組）', 'quantity' => 1, 'unit_price' => '5000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '配合出貨貼標作業添購新機。',
                        'meta' => ['route' => ['manager']],
                        'created_at' => '2026-12-13 10:10:00',
                    ],
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::Rejected,
                        'from_status' => PurchaseOrderStatus::PendingManager->value,
                        'to_status' => PurchaseOrderStatus::Rejected->value,
                        'revision' => 1,
                        'comment' => '未註明印字頭保固年限與原廠耗材相容性，請補齊廠商報價說明後重送。',
                        'meta' => null,
                        'created_at' => '2026-12-13 11:30:00',
                    ],
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Resubmitted,
                        'from_status' => PurchaseOrderStatus::Rejected->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 2,
                        'comment' => '已補附廠商 2 年原廠保固書與碳帶相容規格表，重新提交審核。',
                        'meta' => ['old_total_amount' => '42000.00', 'new_total_amount' => '42000.00', 'route' => ['manager']],
                        'created_at' => '2026-12-13 14:20:00',
                    ],
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::ApprovedFinal,
                        'from_status' => PurchaseOrderStatus::PendingManager->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 2,
                        'comment' => '保固條件齊全且未滿 NT$ 50,000，同意採購結案。',
                        'meta' => null,
                        'created_at' => '2026-12-13 15:05:00',
                    ],
                    [
                        'actor_id' => null,
                        'actor_role' => 'system',
                        'action' => ApprovalAction::ErpSynced,
                        'from_status' => PurchaseOrderStatus::Approved->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 2,
                        'comment' => '回傳 ERP 單號 ERP-202612-8805，重複通知只記一次（HMAC 驗簽・冪等事件 evt_erp_8805）。',
                        'meta' => ['event_id' => 'evt_erp_8805', 'erp_po_no' => 'ERP-202612-8805'],
                        'created_at' => '2026-12-13 15:05:10',
                    ],
                ],
                'webhook_event' => [
                    'event_id' => 'evt_erp_8805',
                    'event_type' => 'erp.po.synced',
                    'processed_at' => '2026-12-13 15:05:10',
                ],
            ],

            // #6：已被財務退回，待申請人陳小明修改並重新送審
            [
                'order_no' => 'PO-202612-006',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '台中廠區備援伺服器與不斷電系統採購',
                'attachments_count' => 2,
                'status' => PurchaseOrderStatus::Rejected,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value, UserRole::Finance->value],
                'erp_po_no' => null,
                'erp_sync_status' => null,
                'erp_attempts' => 0,
                'erp_last_error' => null,
                'created_at' => '2026-12-15 09:30:00',
                'items' => [
                    ['name' => '機架式備援伺服器（雙電源）', 'quantity' => 1, 'unit_price' => '78000.00'],
                    ['name' => '在線式不斷電系統 UPS 3kVA', 'quantity' => 1, 'unit_price' => '18000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '舊備援主機過保，申請汰換並附兩家廠商報價單。',
                        'meta' => ['route' => ['manager', 'finance']],
                        'created_at' => '2026-12-15 09:30:00',
                    ],
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::Approved,
                        'from_status' => PurchaseOrderStatus::PendingManager->value,
                        'to_status' => PurchaseOrderStatus::PendingFinance->value,
                        'revision' => 1,
                        'comment' => '業務需求明確，因達 NT$ 50,000 轉送財務主管複審。',
                        'meta' => null,
                        'created_at' => '2026-12-15 11:15:00',
                    ],
                    [
                        'actor_id' => $wang->id,
                        'actor_role' => UserRole::Finance->value,
                        'action' => ApprovalAction::Rejected,
                        'from_status' => PurchaseOrderStatus::PendingFinance->value,
                        'to_status' => PurchaseOrderStatus::Rejected->value,
                        'revision' => 1,
                        'comment' => '依公司採購管理辦法第 4.2 條，單筆達 NT$ 50,000 須檢附 3 家廠商比價單（目前僅附 2 家），請補齊第 3 家報價後重送。',
                        'meta' => null,
                        'created_at' => '2026-12-15 14:40:00',
                    ],
                ],
            ],

            // #7：研發部跨部門單據，業務部員工與主管均不可見（IDOR 防護演練單）
            [
                'order_no' => 'PO-202612-007',
                'applicant' => $chang,
                'department' => $rdDept,
                'title' => '研發部 GPU 運算工作站採購',
                'attachments_count' => 3,
                'status' => PurchaseOrderStatus::PendingManager,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value, UserRole::Finance->value],
                'erp_po_no' => null,
                'erp_sync_status' => null,
                'erp_attempts' => 0,
                'erp_last_error' => null,
                'created_at' => '2026-12-16 13:30:00',
                'items' => [
                    ['name' => 'GPU 運算工作站（雙 GPU / 128GB）', 'quantity' => 1, 'unit_price' => '92000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chang->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '模型訓練用工作站，已附三家報價。',
                        'meta' => ['route' => ['manager', 'finance']],
                        'created_at' => '2026-12-16 13:30:00',
                    ],
                ],
            ],

            // #8：已核准但 ERP 拋轉失敗單，待財務主管手動重新送出至 ERP
            [
                'order_no' => 'PO-202612-008',
                'applicant' => $chen,
                'department' => $salesDept,
                'title' => '業務部展場活動攤位與展示設備租賃',
                'attachments_count' => 3,
                'status' => PurchaseOrderStatus::Approved,
                'revision' => 1,
                'approval_route' => [UserRole::Manager->value, UserRole::Finance->value],
                'erp_po_no' => null,
                'erp_sync_status' => ErpSyncStatus::Failed,
                'erp_attempts' => 3,
                'erp_last_error' => 'ERP 連線逾時（30 秒未回應）',
                'created_at' => '2026-12-16 09:40:00',
                'items' => [
                    ['name' => '標準展位租賃（3m × 6m）', 'quantity' => 1, 'unit_price' => '48000.00'],
                    ['name' => '55 吋展示螢幕租賃（3 日）', 'quantity' => 4, 'unit_price' => '4000.00'],
                ],
                'logs' => [
                    [
                        'actor_id' => $chen->id,
                        'actor_role' => UserRole::Employee->value,
                        'action' => ApprovalAction::Submitted,
                        'from_status' => PurchaseOrderStatus::Draft->value,
                        'to_status' => PurchaseOrderStatus::PendingManager->value,
                        'revision' => 1,
                        'comment' => '一月份產業展參展，已附三家場佈報價。',
                        'meta' => ['route' => ['manager', 'finance']],
                        'created_at' => '2026-12-16 09:40:00',
                    ],
                    [
                        'actor_id' => $lin->id,
                        'actor_role' => UserRole::Manager->value,
                        'action' => ApprovalAction::Approved,
                        'from_status' => PurchaseOrderStatus::PendingManager->value,
                        'to_status' => PurchaseOrderStatus::PendingFinance->value,
                        'revision' => 1,
                        'comment' => '參展預算已核定，因達 NT$ 50,000 轉送財務主管複審。',
                        'meta' => null,
                        'created_at' => '2026-12-16 11:00:00',
                    ],
                    [
                        'actor_id' => $wang->id,
                        'actor_role' => UserRole::Finance->value,
                        'action' => ApprovalAction::ApprovedFinal,
                        'from_status' => PurchaseOrderStatus::PendingFinance->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '三家比價齊全，准予執行採購。',
                        'meta' => null,
                        'created_at' => '2026-12-16 15:20:00',
                    ],
                    [
                        'actor_id' => null,
                        'actor_role' => 'system',
                        'action' => ApprovalAction::ErpFailed,
                        'from_status' => PurchaseOrderStatus::Approved->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '第 1 次拋轉失敗：ERP 連線逾時（30 秒未回應），1 分鐘後自動重試。',
                        'meta' => ['attempt' => 1],
                        'created_at' => '2026-12-16 15:20:10',
                    ],
                    [
                        'actor_id' => null,
                        'actor_role' => 'system',
                        'action' => ApprovalAction::ErpFailed,
                        'from_status' => PurchaseOrderStatus::Approved->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '第 2 次拋轉失敗：ERP 連線逾時（30 秒未回應），5 分鐘後自動重試。',
                        'meta' => ['attempt' => 2],
                        'created_at' => '2026-12-16 15:21:10',
                    ],
                    [
                        'actor_id' => null,
                        'actor_role' => 'system',
                        'action' => ApprovalAction::ErpFailed,
                        'from_status' => PurchaseOrderStatus::Approved->value,
                        'to_status' => PurchaseOrderStatus::Approved->value,
                        'revision' => 1,
                        'comment' => '已自動重試 3 次仍失敗，標記為拋轉失敗並通知財務主管。核准結果不受影響。',
                        'meta' => ['attempt' => 3],
                        'created_at' => '2026-12-16 15:26:10',
                    ],
                ],
            ],
        ];

        foreach ($scenarios as $scenario) {
            // 使用 BCMath 精確計算每筆明細小計與主單總金額
            $totalAmount = '0.00';
            $preparedItems = [];

            foreach ($scenario['items'] as $item) {
                $subtotal = bcmul((string) $item['quantity'], (string) $item['unit_price'], 2);
                $totalAmount = bcadd($totalAmount, $subtotal, 2);

                $preparedItems[] = [
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $subtotal,
                ];
            }

            $createdAt = Carbon::parse($scenario['created_at']);

            $order = PurchaseOrder::query()->create([
                'order_no' => $scenario['order_no'],
                'applicant_id' => $scenario['applicant']->id,
                'department_id' => $scenario['department']->id,
                'title' => $scenario['title'],
                'total_amount' => $totalAmount,
                'attachments_count' => $scenario['attachments_count'],
                'status' => $scenario['status'],
                'revision' => $scenario['revision'],
                'approval_route' => $scenario['approval_route'],
                'erp_po_no' => $scenario['erp_po_no'],
                'erp_sync_status' => $scenario['erp_sync_status'],
                'erp_attempts' => $scenario['erp_attempts'],
                'erp_last_error' => $scenario['erp_last_error'],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            foreach ($preparedItems as $item) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $order->id,
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $item['subtotal'],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            foreach ($scenario['logs'] as $log) {
                ApprovalLog::query()->create([
                    'purchase_order_id' => $order->id,
                    'actor_id' => $log['actor_id'],
                    'actor_role' => $log['actor_role'],
                    'action' => $log['action'],
                    'from_status' => $log['from_status'],
                    'to_status' => $log['to_status'],
                    'revision' => $log['revision'],
                    'comment' => $log['comment'],
                    'meta' => $log['meta'],
                    'created_at' => Carbon::parse($log['created_at']),
                ]);
            }

            if (isset($scenario['webhook_event'])) {
                $event = $scenario['webhook_event'];
                $payload = json_encode([
                    'event_id' => $event['event_id'],
                    'order_no' => $order->order_no,
                    'erp_po_no' => $order->erp_po_no,
                ], JSON_UNESCAPED_UNICODE);

                WebhookEvent::query()->create([
                    'event_id' => $event['event_id'],
                    'event_type' => $event['event_type'],
                    'payload_hash' => hash('sha256', (string) $payload),
                    'processed_at' => Carbon::parse($event['processed_at']),
                    'created_at' => Carbon::parse($event['processed_at']),
                ]);
            }
        }
    }
}
