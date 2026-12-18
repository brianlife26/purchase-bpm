<?php

namespace App\Console\Commands;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 每日自動還原展示環境資料指令（供 cPanel Cron 與後台手動重置呼叫）。
 */
class DemoResetCommand extends Command
{
    /**
     * 指令名稱與參數。
     *
     * @var string
     */
    protected $signature = 'demo:reset';

    /**
     * 指令說明。
     *
     * @var string
     */
    protected $description = '清空展示資料並還原為乾淨的八筆範例採購單與預設核決規則';

    /**
     * 執行還原作業。
     */
    public function handle(): int
    {
        $tables = [
            'webhook_events',
            'approval_logs',
            'purchase_order_items',
            'purchase_orders',
            'approval_rules',
            'users',
            'departments',
        ];

        $driver = DB::getDriverName();

        // 停用外鍵檢查後依序清空，避免觸發 Eloquent ApprovalLog 不可刪除事件
        Schema::disableForeignKeyConstraints();

        try {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                if ($driver === 'sqlite') {
                    DB::table($table)->delete();
                    DB::statement('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
                } else {
                    DB::table($table)->truncate();
                }
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // 重新寫入八筆範例單與預設核決規則
        $this->call('db:seed', [
            '--class' => DemoDataSeeder::class,
            '--force' => true,
        ]);

        $this->info('展示資料已成功還原為預設八筆採購單與核決權限規則。');

        return self::SUCCESS;
    }
}
