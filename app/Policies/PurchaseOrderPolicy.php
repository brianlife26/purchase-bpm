<?php

namespace App\Policies;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 採購單物件層級權限把關（RBAC ＋ 跨部門 IDOR 防護）。
 * 網頁後台與對外 RESTful API 共用此 Policy 作為唯一權限來源。
 */
class PurchaseOrderPolicy
{
    /**
     * 所有登入角色皆可檢視列表（資料列由 PurchaseOrder::scopeVisibleTo 過濾）。
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * 建立採購單權限：僅員工、部門主管與系統管理員開放；展示環境不開放財務主管建單。
     */
    public function create(User $user): Response
    {
        if ($user->isFinance()) {
            return Response::deny('展示環境無更高層級核決角色，財務主管不開放建立採購單。');
        }

        return Response::allow();
    }

    /**
     * 檢視單筆採購單權限（跨部門隔離 403、排除他人草稿、財務可見路線含財務或拋轉失敗單）。
     */
    public function view(User $user, PurchaseOrder $order): Response
    {
        // 1. 他人草稿一律不可見，僅申請人本人可檢視
        if ($order->status === PurchaseOrderStatus::Draft) {
            return $order->applicant_id === $user->id
                ? Response::allow()
                : Response::deny('您無權檢視他人的草稿採購單。');
        }

        // 2. 申請人永遠看得到本人單據
        if ($order->applicant_id === $user->id) {
            return Response::allow();
        }

        // 3. 系統管理員可檢視非草稿單據
        if ($user->isAdmin()) {
            return Response::allow();
        }

        // 4. 部門主管僅可檢視本部門單據（跨部門一律 403）
        if ($user->isManager()) {
            return $order->department_id === $user->department_id
                ? Response::allow()
                : Response::deny('部門主管無權檢視跨部門採購單。');
        }

        // 5. 財務主管可見：簽核路線含財務（含主管自提小額單簽後仍可見）、待財務複審，或已核准但 ERP 拋轉失敗（不分金額）
        if ($user->isFinance()) {
            $isInFinanceRoute = $order->routeIncludes(UserRole::Finance)
                || $order->status === PurchaseOrderStatus::PendingFinance;

            $isErpFailed = $order->status === PurchaseOrderStatus::Approved
                && $order->erp_sync_status === ErpSyncStatus::Failed;

            if ($isInFinanceRoute || $isErpFailed) {
                return Response::allow();
            }

            return Response::deny('此採購單未納入財務複審路線且無 ERP 拋轉異常，無權檢視。');
        }

        return Response::deny('您無權檢視此採購單。');
    }

    /**
     * 核准採購單權限（禁止自審 SoD、跨部門不可簽核、僅當關角色可操作）。
     */
    public function approve(User $user, PurchaseOrder $order): Response
    {
        if ($order->applicant_id === $user->id) {
            return Response::deny('申請人不可核准自己的採購單（職責分離原則）。');
        }

        if ($user->isManager() && $order->department_id !== $user->department_id) {
            return Response::deny('部門主管無權簽核跨部門採購單。');
        }

        if ($user->isManager() && $order->status === PurchaseOrderStatus::PendingManager) {
            return Response::allow();
        }

        if ($user->isFinance() && $order->status === PurchaseOrderStatus::PendingFinance) {
            return Response::allow();
        }

        return Response::deny('目前關卡不由您簽核，或您無簽核權限。');
    }

    /**
     * 退回採購單權限（與核准權限完全一致）。
     */
    public function reject(User $user, PurchaseOrder $order): Response
    {
        return $this->approve($user, $order);
    }

    /**
     * 退回修改並重新送審權限（僅原申請人本人可操作）。
     */
    public function resubmit(User $user, PurchaseOrder $order): Response
    {
        if ($order->applicant_id !== $user->id) {
            return Response::deny('僅原申請人本人可修改並重新送審此採購單。');
        }

        return Response::allow();
    }

    /**
     * 手動重新拋轉 ERP 權限（限財務主管，不分金額）。
     */
    public function retryErp(User $user, PurchaseOrder $order): Response
    {
        if (! $user->isFinance()) {
            return Response::deny('僅財務主管可手動重新送出至 ERP 系統。');
        }

        return Response::allow();
    }
}
