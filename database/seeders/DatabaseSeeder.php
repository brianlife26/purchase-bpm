<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * 執行應用程式預設種子資料寫入。
     */
    public function run(): void
    {
        $this->call(DemoDataSeeder::class);
    }
}
