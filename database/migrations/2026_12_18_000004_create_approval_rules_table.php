<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立核決權限規則表，動態決定各金額門檻的簽核關卡。
     */
    public function up(): void
    {
        Schema::create('approval_rules', function (Blueprint $table) {
            $table->id()->comment('規則編號');
            $table->unsignedSmallInteger('step_order')->comment('簽核順序');
            $table->string('approver_role', 32)->comment('該關簽核角色');
            $table->decimal('min_amount', 12, 2)->default('0.00')->comment('觸發門檻金額 DECIMAL(12,2)');
            $table->boolean('is_active')->default(true)->comment('是否啟用');
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('最後修改人');
            $table->timestamps();

            $table->index(['is_active', 'step_order'], 'idx_rules_active_step');
        });
    }

    /**
     * 刪除核決權限規則表。
     */
    public function down(): void
    {
        Schema::dropIfExists('approval_rules');
    }
};
