<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 建立部門主檔並擴充員工帳號表（所屬部門與系統角色）。
     */
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id()->comment('部門編號');
            $table->string('code', 32)->unique()->comment('部門代碼');
            $table->string('name', 100)->comment('部門名稱');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')
                ->nullable()
                ->after('id')
                ->constrained('departments')
                ->nullOnDelete()
                ->comment('所屬部門');

            $table->string('role', 32)
                ->default('employee')
                ->after('email')
                ->index()
                ->comment('系統角色：employee/manager/finance/admin');
        });
    }

    /**
     * 還原員工帳號欄位並刪除部門主檔。
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
            $table->dropIndex(['role']);
            $table->dropColumn('role');
        });

        Schema::dropIfExists('departments');
    }
};
