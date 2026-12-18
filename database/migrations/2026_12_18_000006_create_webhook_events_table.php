<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立 ERP 外部回呼防重表，透過 event_id 唯一索引實作冪等防護。
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id()->comment('紀錄編號');
            $table->string('event_id', 128)->unique()->comment('外部事件唯一編號');
            $table->string('event_type', 64)->comment('事件類型固定代號');
            $table->char('payload_hash', 64)->comment('原始內容 SHA-256 指紋');
            $table->timestamp('processed_at')->nullable()->comment('處理完成時間');
            $table->timestamp('created_at')->useCurrent()->comment('接收時間');
        });
    }

    /**
     * 刪除 ERP 外部回呼防重表。
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
