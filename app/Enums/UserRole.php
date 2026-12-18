<?php

namespace App\Enums;

/**
 * 系統使用者角色列舉。
 */
enum UserRole: string
{
    case Employee = 'employee';
    case Manager = 'manager';
    case Finance = 'finance';
    case Admin = 'admin';

    /**
     * 取得繁體中文顯示名稱。
     */
    public function label(): string
    {
        return match ($this) {
            self::Employee => '一般員工',
            self::Manager => '部門主管',
            self::Finance => '財務主管',
            self::Admin => '系統管理員',
        };
    }

    /**
     * 對應此簽核角色所等待的採購單狀態。
     */
    public function pendingStatus(): ?PurchaseOrderStatus
    {
        return match ($this) {
            self::Manager => PurchaseOrderStatus::PendingManager,
            self::Finance => PurchaseOrderStatus::PendingFinance,
            default => null,
        };
    }
}
