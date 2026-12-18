<?php

namespace App\Enums;

use InvalidArgumentException;

/**
 * 採購單簽核狀態列舉。
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case PendingManager = 'pending_manager';
    case PendingFinance = 'pending_finance';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * 取得繁體中文顯示名稱。
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => '草稿',
            self::PendingManager => '待部門主管核准',
            self::PendingFinance => '待財務主管複審',
            self::Approved => '已核准結案',
            self::Rejected => '已退回待修改',
        };
    }

    /**
     * 依簽核角色轉換為對應的待審狀態。
     */
    public static function forApproverRole(UserRole|string $role): self
    {
        $roleEnum = $role instanceof UserRole ? $role : UserRole::from($role);

        return match ($roleEnum) {
            UserRole::Manager => self::PendingManager,
            UserRole::Finance => self::PendingFinance,
            default => throw new InvalidArgumentException("不支援的簽核角色：{$roleEnum->value}"),
        };
    }

    /**
     * 取得目前狀態對應的待簽核角色，非待審狀態回傳 null。
     */
    public function currentApproverRole(): ?UserRole
    {
        return match ($this) {
            self::PendingManager => UserRole::Manager,
            self::PendingFinance => UserRole::Finance,
            default => null,
        };
    }

    /**
     * 是否處於待審核中。
     */
    public function isPending(): bool
    {
        return in_array($this, [self::PendingManager, self::PendingFinance], true);
    }
}
