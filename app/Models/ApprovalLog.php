<?php

namespace App\Models;

use App\Enums\ApprovalAction;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * 不可竄改簽核紀錄模型（Audit Log）。
 * 只允許新增，應用層禁止更新與刪除，確保稽核軌跡完整。
 */
class ApprovalLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'purchase_order_id',
        'actor_id',
        'actor_role',
        'action',
        'from_status',
        'to_status',
        'revision',
        'comment',
        'meta',
        'created_at',
    ];

    /**
     * 屬性型別轉換。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => ApprovalAction::class,
            'revision' => 'integer',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * 攔截更新與刪除行為，確保 Audit Log 不可竄改。
     */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('簽核紀錄（approval_logs）為不可竄改稽核軌跡，禁止修改。');
        });

        static::deleting(function (): void {
            throw new LogicException('簽核紀錄（approval_logs）為不可竄改稽核軌跡，禁止刪除。');
        });
    }

    /**
     * 所屬採購主單。
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * 操作人（系統自動執行時為 null）。
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
