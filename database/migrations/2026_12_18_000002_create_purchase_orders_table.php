<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立採購主單資料表，含 DECIMAL(12,2) 金額欄位與複合索引 idx_dept_status_created。
     */
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id()->comment('主單編號');
            $table->string('order_no', 32)->unique()->comment('採購單號');
            $table->foreignId('applicant_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->comment('申請人');
            $table->foreignId('department_id')
                ->constrained('departments')
                ->restrictOnDelete()
                ->comment('申請部門');
            $table->string('title', 200)->comment('採購事由');
            $table->decimal('total_amount', 12, 2)->default('0.00')->comment('後端重算總金額 DECIMAL(12,2)');
            $table->unsignedSmallInteger('attachments_count')->default(0)->comment('報價單附件數');
            $table->string('status', 32)->default('draft')->comment('簽核狀態');
            $table->unsignedInteger('revision')->default(1)->comment('送審版次');
            $table->json('approval_route')->nullable()->comment('鎖定簽核路線 JSON');

            // ERP 拋轉狀態與簽核狀態完全分離，方便失敗重送與對帳
            $table->string('erp_po_no', 64)->nullable()->comment('ERP 單號');
            $table->string('erp_sync_status', 32)->nullable()->comment('ERP 拋轉狀態：pending/synced/failed');
            $table->unsignedSmallInteger('erp_attempts')->default(0)->comment('ERP 拋轉次數');
            $table->text('erp_last_error')->nullable()->comment('ERP 最後錯誤訊息');

            // Phase 2 擴充預留欄位
            $table->string('ai_risk_level', 32)->nullable()->comment('預留 AI 風險等級');
            $table->text('ai_audit_summary')->nullable()->comment('預留 AI 預審摘要');

            $table->timestamps();

            // 核心列表複合索引（十萬筆效能實測與游標分頁專用）
            $table->index(['department_id', 'status', 'created_at'], 'idx_dept_status_created');
            $table->index(['applicant_id', 'status'], 'idx_applicant_status');
            $table->index(['status', 'erp_sync_status'], 'idx_status_erp_sync');
        });
    }

    /**
     * 刪除採購主單資料表。
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
