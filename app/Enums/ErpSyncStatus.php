<?php

namespace App\Enums;

/**
 * ERP 拋轉同步狀態列舉（與採購簽核狀態分離）。
 */
enum ErpSyncStatus: string
{
    case Pending = 'pending';
    case Synced = 'synced';
    case Failed = 'failed';

    /**
     * 取得繁體中文顯示名稱。
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => '拋轉中',
            self::Synced => '已同步',
            self::Failed => '拋轉失敗',
        };
    }
}
