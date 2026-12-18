<?php

namespace Database\Seeders;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\Department;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 十萬筆採購單效能壓測 Seeder（僅供本機 Docker MySQL 8 執行 EXPLAIN 對比實測用）。
 * 壓測完成後請務必執行 `php artisan demo:reset` 還原回八筆展示劇本單據。
 */
class BenchmarkSeeder extends Seeder
{
    /**
     * 預設寫入十萬筆模擬採購單。
     */
    private const TOTAL_RECORDS = 100000;

    /**
     * 單批批次寫入筆數，避免超出 MySQL max_allowed_packet。
     */
    private const CHUNK_SIZE = 2000;

    /**
     * 寫入十萬筆採購主單資料並更新資料表索引統計資訊。
     */
    public function run(): void
    {
        // 若尚未建立基礎部門與帳號，先補齊範例基礎資料
        if (Department::query()->count() === 0 || User::query()->count() === 0) {
            $this->call(DemoDataSeeder::class);
        }

        $salesDeptId = (int) Department::query()->where('code', 'SALES')->value('id');
        $rdDeptId = (int) Department::query()->where('code', 'RD')->value('id');
        $finDeptId = (int) Department::query()->where('code', 'FIN')->value('id');

        $chenId = (int) User::query()->where('email', 'chen@example.com')->value('id');
        $linId = (int) User::query()->where('email', 'lin@example.com')->value('id');
        $changId = (int) User::query()->where('email', 'chang@example.com')->value('id');
        $wangId = (int) User::query()->where('email', 'wang@example.com')->value('id');

        DB::disableQueryLog();

        // 先清除既有壓測單（以 BM- 開頭），確保可重複執行
        DB::table('purchase_orders')->where('order_no', 'like', 'BM-%')->delete();

        $baseTime = Carbon::create(2026, 1, 1, 0, 0, 0);
        $routeSmall = json_encode(['manager'], JSON_UNESCAPED_UNICODE);
        $routeLarge = json_encode(['manager', 'finance'], JSON_UNESCAPED_UNICODE);

        $batch = [];
        for ($i = 1; $i <= self::TOTAL_RECORDS; $i++) {
            // 讓業務部「已核准」累積約 55,000 筆，使 OFFSET 50000 深層分頁能真實命中資料
            $mod = $i % 20;
            if ($mod < 11) {
                $deptId = $salesDeptId;
                $applicantId = ($i % 3 === 0) ? $linId : $chenId;
                $status = PurchaseOrderStatus::Approved->value;
                $erpStatus = ErpSyncStatus::Synced->value;
            } elseif ($mod < 14) {
                $deptId = $salesDeptId;
                $applicantId = $chenId;
                $status = ($mod === 11)
                    ? PurchaseOrderStatus::PendingManager->value
                    : (($mod === 12) ? PurchaseOrderStatus::PendingFinance->value : PurchaseOrderStatus::Rejected->value);
                $erpStatus = null;
            } elseif ($mod < 18) {
                $deptId = $rdDeptId;
                $applicantId = $changId;
                $status = ($mod % 2 === 0)
                    ? PurchaseOrderStatus::Approved->value
                    : PurchaseOrderStatus::PendingManager->value;
                $erpStatus = $status === PurchaseOrderStatus::Approved->value ? ErpSyncStatus::Synced->value : null;
            } else {
                $deptId = $finDeptId;
                $applicantId = $wangId;
                $status = PurchaseOrderStatus::Approved->value;
                $erpStatus = ErpSyncStatus::Synced->value;
            }

            $amount = number_format(1200 + (($i * 37) % 120000), 2, '.', '');
            $isLarge = bccomp($amount, '50000.00', 2) >= 0;

            // 每筆間隔 180 秒，均勻分佈於 2026 年度內
            $ts = $baseTime->copy()->addSeconds($i * 180)->format('Y-m-d H:i:s');

            $batch[] = [
                'order_no' => sprintf('BM-2026-%06d', $i),
                'applicant_id' => $applicantId,
                'department_id' => $deptId,
                'title' => '壓測採購申請單 #'.$i,
                'total_amount' => $amount,
                'attachments_count' => $i % 3,
                'status' => $status,
                'revision' => 1,
                'approval_route' => $isLarge ? $routeLarge : $routeSmall,
                'erp_po_no' => $erpStatus === ErpSyncStatus::Synced->value ? sprintf('ERP-BM-%06d', $i) : null,
                'erp_sync_status' => $erpStatus,
                'erp_attempts' => $erpStatus === ErpSyncStatus::Synced->value ? 1 : 0,
                'erp_last_error' => null,
                'ai_risk_level' => null,
                'ai_audit_summary' => null,
                'created_at' => $ts,
                'updated_at' => $ts,
            ];

            if (count($batch) >= self::CHUNK_SIZE) {
                DB::table('purchase_orders')->insert($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('purchase_orders')->insert($batch);
        }

        // 更新 MySQL 統計資訊，確保 EXPLAIN 採用最新索引基數
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ANALYZE TABLE purchase_orders');
        }
    }
}
