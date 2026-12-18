<?php

namespace App\Enums;

/**
 * 簽核歷程動作類型列舉。
 */
enum ApprovalAction: string
{
    case Submitted = 'submitted';
    case SubmittedSodSkipped = 'submitted_sod_skipped';
    case Approved = 'approved';
    case ApprovedFinal = 'approved_final';
    case Rejected = 'rejected';
    case Resubmitted = 'resubmitted';
    case ErpSynced = 'erp_synced';
    case ErpFailed = 'erp_failed';
    case ErpRetried = 'erp_retried';

    /**
     * 取得繁體中文動作說明。
     */
    public function label(): string
    {
        return match ($this) {
            self::Submitted => '送出申請',
            self::SubmittedSodSkipped => '主管自提・自動升級跳關',
            self::Approved => '初審核准・流轉下一關',
            self::ApprovedFinal => '核准結案',
            self::Rejected => '退回修改',
            self::Resubmitted => '修改後重新送審',
            self::ErpSynced => '拋轉入 ERP 系統並完成立帳',
            self::ErpFailed => 'ERP 拋轉失敗',
            self::ErpRetried => '財務主管手動重送 ERP',
        };
    }
}
