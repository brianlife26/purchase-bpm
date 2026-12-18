<?php

declare(strict_types=1);

/**
 * 十萬筆採購單 MySQL 8 EXPLAIN 與實際查詢耗時對比腳本。
 * 執行方式（於本機 Docker 容器內）：
 *   docker compose exec -T app php artisan db:seed --class=BenchmarkSeeder
 *   docker compose exec -T app php scripts/benchmark_explain.php
 *   docker compose exec -T app php artisan demo:reset
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$totalCount = DB::table('purchase_orders')->count();
$salesDeptId = (int) DB::table('departments')->where('code', 'SALES')->value('id');
$salesApprovedCount = DB::table('purchase_orders')
    ->where('department_id', $salesDeptId)
    ->where('status', 'approved')
    ->count();

echo "=== 十萬筆採購單 MySQL 8 EXPLAIN 實測報告 ===\n";
echo "資料表總筆數：{$totalCount}\n";
echo "業務部（department_id={$salesDeptId}）已核准筆數：{$salesApprovedCount}\n\n";

// 找出第 50,000 筆左右的游標邊界，讓兩種查詢定位到同一批深層分頁結果
$cursorBoundary = DB::table('purchase_orders')
    ->where('department_id', $salesDeptId)
    ->where('status', 'approved')
    ->orderByDesc('created_at')
    ->orderByDesc('id')
    ->offset(49999)
    ->limit(1)
    ->first(['id', 'created_at']);

if ($cursorBoundary === null) {
    fwrite(STDERR, "錯誤：資料量不足 50,000 筆，請先執行 BenchmarkSeeder。\n");
    exit(1);
}

$cursorCreatedAt = (string) $cursorBoundary->created_at;
$cursorId = (int) $cursorBoundary->id;
echo "深層分頁定位游標：created_at = {$cursorCreatedAt}, id = {$cursorId}\n\n";

// 1. 優化前：忽略所有複合索引（模擬全表掃描 + filesort + OFFSET 50000）
$beforeSql = <<<SQL
SELECT id, order_no, title, total_amount, status, created_at
FROM purchase_orders IGNORE INDEX (idx_dept_status_created, idx_status_erp_sync)
WHERE department_id = ? AND status = 'approved'
ORDER BY created_at DESC, id DESC
LIMIT 20 OFFSET 50000
SQL;

// 2. 優化後：命中複合索引 idx_dept_status_created + 游標分頁（零 OFFSET、零 filesort）
$afterSql = <<<SQL
SELECT id, order_no, title, total_amount, status, created_at
FROM purchase_orders
WHERE department_id = ?
  AND status = 'approved'
  AND (created_at < ? OR (created_at = ? AND id < ?))
ORDER BY created_at DESC, id DESC
LIMIT 20
SQL;

echo "--- [優化前] EXPLAIN（無複合索引 + OFFSET 50000）---\n";
$beforeExplain = DB::select('EXPLAIN '.$beforeSql, [$salesDeptId]);
foreach ($beforeExplain as $row) {
    echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
}

echo "\n--- [優化前] 連跑 5 次實測耗時（ms）---\n";
$beforeTimes = [];
$beforeRows = 0;
for ($i = 1; $i <= 5; $i++) {
    $t0 = microtime(true);
    $res = DB::select($beforeSql, [$salesDeptId]);
    $ms = (microtime(true) - $t0) * 1000;
    $beforeTimes[] = round($ms, 2);
    $beforeRows = count($res);
}
sort($beforeTimes);
echo '回傳筆數：'.$beforeRows.' | 5 次耗時（ms）：'.implode(', ', $beforeTimes).' | 中位數：'.$beforeTimes[2]." ms\n";

echo "\n--- [優化前] EXPLAIN ANALYZE ---\n";
$beforeAnalyze = DB::select('EXPLAIN ANALYZE '.$beforeSql, [$salesDeptId]);
foreach ($beforeAnalyze as $row) {
    echo ($row->EXPLAIN ?? json_encode($row))."\n";
}

echo "\n--- [優化後] EXPLAIN（複合索引 idx_dept_status_created + 游標分頁）---\n";
$afterExplain = DB::select('EXPLAIN '.$afterSql, [$salesDeptId, $cursorCreatedAt, $cursorCreatedAt, $cursorId]);
foreach ($afterExplain as $row) {
    echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
}

echo "\n--- [優化後] 連跑 5 次實測耗時（ms）---\n";
$afterTimes = [];
$afterRows = 0;
for ($i = 1; $i <= 5; $i++) {
    $t0 = microtime(true);
    $res = DB::select($afterSql, [$salesDeptId, $cursorCreatedAt, $cursorCreatedAt, $cursorId]);
    $ms = (microtime(true) - $t0) * 1000;
    $afterTimes[] = round($ms, 2);
    $afterRows = count($res);
}
sort($afterTimes);
echo '回傳筆數：'.$afterRows.' | 5 次耗時（ms）：'.implode(', ', $afterTimes).' | 中位數：'.$afterTimes[2]." ms\n";

echo "\n--- [優化後] EXPLAIN ANALYZE ---\n";
$afterAnalyze = DB::select('EXPLAIN ANALYZE '.$afterSql, [$salesDeptId, $cursorCreatedAt, $cursorCreatedAt, $cursorId]);
foreach ($afterAnalyze as $row) {
    echo ($row->EXPLAIN ?? json_encode($row))."\n";
}
