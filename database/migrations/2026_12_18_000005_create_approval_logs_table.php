<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立不可竄改簽核紀錄表（Audit Log），只新增不修改不刪除。
     */
    public function up(): void
    {
        Schema::create('approval_logs', function (Blueprint $table) {
            $table->id()->comment('紀錄編號');
            $table->foreignId('purchase_order_id')
                ->constrained('purchase_orders')
                ->cascadeOnDelete()
                ->comment('所屬採購單');
            $table->foreignId('actor_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('操作人');
            $table->string('actor_role', 32)->comment('操作當下角色');
            $table->string('action', 64)->comment('動作類型');
            $table->string('from_status', 32)->nullable()->comment('變更前狀態');
            $table->string('to_status', 32)->comment('變更後狀態');
            $table->unsignedInteger('revision')->default(1)->comment('對應版次');
            $table->text('comment')->nullable()->comment('簽核或退回意見');
            $table->json('meta')->nullable()->comment('前後差異與路線變化 JSON');
            $table->timestamp('created_at')->useCurrent()->comment('發生時間');

            $table->index(['purchase_order_id', 'created_at'], 'idx_logs_order_created');
        });
    }

    /**
     * 刪除簽核紀錄表。
     */
    public function down(): void
    {
        Schema::dropIfExists('approval_logs');
    }
};
