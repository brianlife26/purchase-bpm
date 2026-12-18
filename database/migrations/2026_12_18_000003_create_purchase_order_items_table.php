<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立採購明細資料表，單價與小計一律使用 DECIMAL(12,2)。
     */
    public function up(): void
    {
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id()->comment('明細編號');
            $table->foreignId('purchase_order_id')
                ->constrained('purchase_orders')
                ->cascadeOnDelete()
                ->comment('所屬採購單');
            $table->string('name', 200)->comment('品項名稱規格');
            $table->unsignedInteger('quantity')->comment('採購數量');
            $table->decimal('unit_price', 12, 2)->comment('單價 DECIMAL(12,2)');
            $table->decimal('subtotal', 12, 2)->comment('後端重算小計 DECIMAL(12,2)');
            $table->timestamps();
        });
    }

    /**
     * 刪除採購明細資料表。
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
    }
};
