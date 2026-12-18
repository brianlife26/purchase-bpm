<?php

namespace App\Models;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 採購主單模型。
 */
class PurchaseOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_no',
        'applicant_id',
        'department_id',
        'title',
        'total_amount',
        'attachments_count',
        'status',
        'revision',
        'approval_route',
        'erp_po_no',
        'erp_sync_status',
        'erp_attempts',
        'erp_last_error',
        'ai_risk_level',
        'ai_audit_summary',
    ];

    /**
     * 屬性型別轉換。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'attachments_count' => 'integer',
            'status' => PurchaseOrderStatus::class,
            'revision' => 'integer',
            'approval_route' => 'array',
            'erp_sync_status' => ErpSyncStatus::class,
            'erp_attempts' => 'integer',
        ];
    }

    /**
     * 申請人。
     */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    /**
     * 申請部門。
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * 採購品項明細。
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * 不可竄改簽核歷程。
     */
    public function approvalLogs(): HasMany
    {
        return $this->hasMany(ApprovalLog::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * 依使用者角色與部門過濾可見採購單（與 PurchaseOrderPolicy::view 規則一致，並排除他人草稿）。
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query->where(function (Builder $q) use ($user): void {
                $q->where('status', '!=', PurchaseOrderStatus::Draft->value)
                    ->orWhere('applicant_id', $user->id);
            });
        }

        if ($user->isManager()) {
            return $query->where(function (Builder $q) use ($user): void {
                $q->where('applicant_id', $user->id)
                    ->orWhere(function (Builder $deptQuery) use ($user): void {
                        $deptQuery->where('department_id', $user->department_id)
                            ->where('status', '!=', PurchaseOrderStatus::Draft->value);
                    });
            });
        }

        if ($user->isFinance()) {
            return $query->where(function (Builder $q) use ($user): void {
                $q->where('applicant_id', $user->id)
                    ->orWhere(function (Builder $finQuery): void {
                        $finQuery->where('status', '!=', PurchaseOrderStatus::Draft->value)
                            ->where(function (Builder $cond): void {
                                $cond->whereJsonContains('approval_route', UserRole::Finance->value)
                                    ->orWhere('status', PurchaseOrderStatus::PendingFinance->value)
                                    ->orWhere(function (Builder $erpFailed): void {
                                        $erpFailed->where('status', PurchaseOrderStatus::Approved->value)
                                            ->where('erp_sync_status', ErpSyncStatus::Failed->value);
                                    });
                            });
                    });
            });
        }

        // 一般員工僅可檢視自己申請的採購單
        return $query->where('applicant_id', $user->id);
    }

    /**
     * 檢查鎖定簽核路線是否包含指定角色。
     */
    public function routeIncludes(UserRole|string $role): bool
    {
        $roleValue = $role instanceof UserRole ? $role->value : $role;

        return in_array($roleValue, $this->approval_route ?? [], true);
    }

    /**
     * 單據離開草稿與退回狀態後即鎖定，禁止修改明細。
     */
    public function isLockedForEditing(): bool
    {
        return ! in_array($this->status, [
            PurchaseOrderStatus::Draft,
            PurchaseOrderStatus::Rejected,
        ], true);
    }
}
