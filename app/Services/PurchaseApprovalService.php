<?php

namespace App\Services;

use App\Enums\ApprovalAction;
use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\ApprovalLog;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 採購單核准與退回狀態機服務。
 * 所有簽核操作一律包於資料庫交易與悲觀行鎖（lockForUpdate），防連點重複核准與競態條件。
 */
class PurchaseApprovalService
{
    /**
     * 核准採購單並推進至下一簽核關卡；若為最後一關則結案並於交易提交後觸發 ERP 拋轉。
     *
     * @throws AuthorizationException
     */
    public function approve(PurchaseOrder $order, User $actor, ?string $comment = null): PurchaseOrder
    {
        $cleanComment = $comment !== null ? trim($comment) : null;

        $updated = DB::transaction(function () use ($order, $actor, $cleanComment): PurchaseOrder {
            /** @var PurchaseOrder $locked */
            $locked = PurchaseOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCanActOnCurrentStep($locked, $actor);

            $fromStatus = $locked->status;
            $currentRole = $fromStatus->currentApproverRole();
            $route = $locked->approval_route ?? [];

            $currentIndex = array_search($currentRole?->value, $route, true);
            $nextRole = ($currentIndex !== false && isset($route[$currentIndex + 1]))
                ? $route[$currentIndex + 1]
                : null;

            if ($nextRole !== null) {
                // 流轉至下一關簽核角色
                $nextStatus = PurchaseOrderStatus::forApproverRole($nextRole);
                $locked->update([
                    'status' => $nextStatus,
                ]);

                ApprovalLog::query()->create([
                    'purchase_order_id' => $locked->id,
                    'actor_id' => $actor->id,
                    'actor_role' => $actor->role->value,
                    'action' => ApprovalAction::Approved,
                    'from_status' => $fromStatus->value,
                    'to_status' => $nextStatus->value,
                    'revision' => $locked->revision,
                    'comment' => $cleanComment !== null && $cleanComment !== '' ? $cleanComment : '初審核准，轉送下一關簽核。',
                    'meta' => [
                        'next_role' => $nextRole,
                    ],
                ]);
            } else {
                // 最後一關核准結案，標記 ERP 待拋轉並於交易提交後解耦觸發
                $locked->update([
                    'status' => PurchaseOrderStatus::Approved,
                    'erp_sync_status' => ErpSyncStatus::Pending,
                ]);

                ApprovalLog::query()->create([
                    'purchase_order_id' => $locked->id,
                    'actor_id' => $actor->id,
                    'actor_role' => $actor->role->value,
                    'action' => ApprovalAction::ApprovedFinal,
                    'from_status' => $fromStatus->value,
                    'to_status' => PurchaseOrderStatus::Approved->value,
                    'revision' => $locked->revision,
                    'comment' => $cleanComment !== null && $cleanComment !== '' ? $cleanComment : '同意採購，核准結案。',
                    'meta' => null,
                ]);

                $orderId = $locked->id;
                DB::afterCommit(function () use ($orderId): void {
                    if (class_exists(ErpSyncService::class)) {
                        app(ErpSyncService::class)->dispatchAfterApproval($orderId);
                    }
                });
            }

            return $locked;
        });

        // 交易提交後重新讀取，確保包含 afterCommit 回寫的最新 ERP 狀態與紀錄
        return $updated->fresh(['items', 'applicant', 'department', 'approvalLogs']);
    }

    /**
     * 退回採購單並強制要求填寫退回原因，狀態轉為 rejected 供原申請人修改重送。
     *
     * @throws AuthorizationException
     */
    public function reject(PurchaseOrder $order, User $actor, string $reason): PurchaseOrder
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new InvalidArgumentException('退回採購單必須填寫退回原因。');
        }

        return DB::transaction(function () use ($order, $actor, $cleanReason): PurchaseOrder {
            /** @var PurchaseOrder $locked */
            $locked = PurchaseOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCanActOnCurrentStep($locked, $actor);

            $fromStatus = $locked->status;

            $locked->update([
                'status' => PurchaseOrderStatus::Rejected,
            ]);

            ApprovalLog::query()->create([
                'purchase_order_id' => $locked->id,
                'actor_id' => $actor->id,
                'actor_role' => $actor->role->value,
                'action' => ApprovalAction::Rejected,
                'from_status' => $fromStatus->value,
                'to_status' => PurchaseOrderStatus::Rejected->value,
                'revision' => $locked->revision,
                'comment' => $cleanReason,
                'meta' => null,
            ]);

            return $locked;
        });

        // 交易提交後重新讀取，確保包含 afterCommit 回寫的最新 ERP 狀態與紀錄
        return $updated->fresh(['items', 'applicant', 'department', 'approvalLogs']);
    }

    /**
     * 嚴格檢查操作人是否有權簽核目前關卡，並明確區分 403 越權與 409 連點／狀態衝突。
     *
     * @throws AuthorizationException
     */
    protected function assertCanActOnCurrentStep(PurchaseOrder $locked, User $actor): void
    {
        // 1. 職責分離（SoD）：申請人絕不可簽核自己的單據
        if ($locked->applicant_id === $actor->id) {
            throw new AuthorizationException('申請人不可簽核自己的採購單（職責分離原則）。');
        }

        // 2. 一般員工不具備簽核權限
        if ($actor->isEmployee()) {
            throw new AuthorizationException('一般員工無權簽核採購單。');
        }

        // 3. 部門主管僅能簽核本部門採購單（防止跨部門越權）
        if ($actor->isManager() && $locked->department_id !== $actor->department_id) {
            throw new AuthorizationException('部門主管無權簽核跨部門採購單。');
        }

        // 4. 單據已離開待審狀態（例如已結案或已退回）：連點或競態一律回傳 409 Conflict
        if (! $locked->status->isPending()) {
            throw new HttpException(409, '此採購單目前非待審狀態，無法重複簽核。');
        }

        // 5. 比對目前關卡角色
        $expectedRole = $locked->status->currentApproverRole();
        if ($actor->role === $expectedRole) {
            return;
        }

        // 若操作人角色在路線中位於目前關卡之前，代表該關卡已被簽核流轉（連點重複送出），回傳 409
        $route = $locked->approval_route ?? [];
        $actorIndex = array_search($actor->role->value, $route, true);
        $expectedIndex = array_search($expectedRole?->value, $route, true);

        if ($actorIndex !== false && $expectedIndex !== false && $actorIndex < $expectedIndex) {
            throw new HttpException(409, '此關卡已簽核完成並流轉至下一關，請勿重複送出。');
        }

        throw new AuthorizationException('目前關卡不由您簽核。');
    }
}
