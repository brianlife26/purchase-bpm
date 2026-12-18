<?php

namespace App\Http\Controllers\Web;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * 企業後台採購單網頁控制器（列表、詳情、建單、簽核、退回重送、財務重送 ERP）。
 * 所有商業邏輯皆委派共用 Service 與 PurchaseOrderPolicy，控制器不寫計算或狀態機規則。
 */
class PurchaseOrderWebController extends WebBaseController
{
    /**
     * 採購簽核列表頁：KPI 摘要、關鍵字搜尋、狀態快篩、游標分頁與即時 SQL 效能條。
     */
    public function index(Request $request): View
    {
        $layout = $this->sharedLayoutData($request, 'dashboard');
        /** @var User $user */
        $user = $layout['currentUser'];

        $filter = (string) $request->query('filter', 'all');
        if (! in_array($filter, ['all', 'mine', 'pending', 'rejected', 'approved'], true)) {
            $filter = 'all';
        }
        $search = trim((string) $request->query('q', ''));

        // 先計算目前角色可見範圍的 KPI 摘要（全數由後端 BCMath 精確加總）
        $visibleOrdersForKpi = PurchaseOrder::query()
            ->visibleTo($user)
            ->get(['id', 'applicant_id', 'department_id', 'total_amount', 'status', 'erp_sync_status', 'approval_route']);

        $myPendingCount = 0;
        $myPendingAmount = '0.00';
        $syncedCount = 0;
        $syncFailedCount = 0;

        foreach ($visibleOrdersForKpi as $order) {
            if (Gate::forUser($user)->allows('approve', $order)) {
                $myPendingCount++;
                $myPendingAmount = bcadd($myPendingAmount, (string) $order->total_amount, 2);
            }

            if ($order->status === PurchaseOrderStatus::Approved) {
                if ($order->erp_sync_status === ErpSyncStatus::Synced) {
                    $syncedCount++;
                } elseif ($order->erp_sync_status === ErpSyncStatus::Failed) {
                    $syncFailedCount++;
                }
            }
        }

        // 開啟 SQL 查詢監測，實測列表主查詢的條數與耗時（零 N+1）
        DB::flushQueryLog();
        DB::enableQueryLog();

        $query = PurchaseOrder::query()
            ->with(['applicant', 'department'])
            ->visibleTo($user);

        $this->applyListFilter($query, $user, $filter);

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('order_no', 'like', $like)
                    ->orWhere('title', 'like', $like)
                    ->orWhereHas('applicant', fn (Builder $aq) => $aq->where('name', 'like', $like))
                    ->orWhereHas('department', fn (Builder $dq) => $dq->where('name', 'like', $like));
            });
        }

        $orders = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(20)
            ->withQueryString();

        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $sqlCount = count($queryLog);
        $sqlTimeMs = round(
            array_reduce($queryLog, fn (float $sum, array $entry): float => $sum + (float) ($entry['time'] ?? 0), 0.0),
            2
        );

        return view('orders.index', array_merge($layout, [
            'orders' => $orders,
            'activeFilter' => $filter,
            'searchQuery' => $search,
            'kpi' => [
                'pending_count' => $myPendingCount,
                'pending_amount' => $myPendingAmount,
                'synced_count' => $syncedCount,
                'sync_failed_count' => $syncFailedCount,
                'total_visible' => $visibleOrdersForKpi->count(),
            ],
            'telemetry' => [
                'sql_count' => $sqlCount,
                'sql_time_ms' => $sqlTimeMs,
                'index_name' => 'idx_dept_status_created',
            ],
        ]));
    }

    /**
     * 套用列表狀態快速篩選條件。
     */
    protected function applyListFilter(Builder $query, User $user, string $filter): void
    {
        if ($filter === 'mine') {
            if ($user->isManager()) {
                $query->where('status', PurchaseOrderStatus::PendingManager->value)
                    ->where('department_id', $user->department_id)
                    ->where('applicant_id', '!=', $user->id);
            } elseif ($user->isFinance()) {
                $query->where('status', PurchaseOrderStatus::PendingFinance->value)
                    ->where('applicant_id', '!=', $user->id);
            } else {
                // 一般員工無待簽核單據
                $query->whereRaw('1 = 0');
            }
        } elseif ($filter === 'pending') {
            $query->whereIn('status', [
                PurchaseOrderStatus::PendingManager->value,
                PurchaseOrderStatus::PendingFinance->value,
            ]);
        } elseif ($filter === 'rejected') {
            $query->where('status', PurchaseOrderStatus::Rejected->value);
        } elseif ($filter === 'approved') {
            $query->where('status', PurchaseOrderStatus::Approved->value);
        }
    }

    /**
     * 取得狀態徽章樣式與顯示名稱。
     *
     * @return array{label: string, class: string}
     */
    public static function statusBadge(PurchaseOrderStatus $status): array
    {
        return match ($status) {
            PurchaseOrderStatus::Draft => ['label' => $status->label(), 'class' => ''],
            PurchaseOrderStatus::PendingManager => ['label' => $status->label(), 'class' => 'badge-amber'],
            PurchaseOrderStatus::PendingFinance => ['label' => $status->label(), 'class' => 'badge-blue'],
            PurchaseOrderStatus::Approved => ['label' => $status->label(), 'class' => 'badge-green'],
            PurchaseOrderStatus::Rejected => ['label' => $status->label(), 'class' => 'badge-red'],
        };
    }

    /**
     * 取得 ERP 同步狀態徽章樣式與白話文字。
     *
     * @return array{label: string, class: string}
     */
    public static function erpBadge(PurchaseOrder $order): array
    {
        if ($order->status !== PurchaseOrderStatus::Approved) {
            return ['label' => '待結案拋轉', 'class' => ''];
        }

        if ($order->erp_sync_status === ErpSyncStatus::Failed) {
            return ['label' => '拋轉失敗・待財務主管重新送出', 'class' => 'badge-red'];
        }

        if ($order->erp_sync_status === ErpSyncStatus::Pending) {
            return ['label' => '拋轉中', 'class' => 'badge-amber'];
        }

        return ['label' => $order->erp_po_no ?: '已同步', 'class' => 'badge-green mono'];
    }

    /**
     * 組合採購單簽核路徑摘要文字。
     */
    public static function routeSummaryText(PurchaseOrder $order): string
    {
        $parts = [];
        $parts[] = bccomp((string) $order->total_amount, '50000.00', 2) >= 0
            ? '滿 5 萬加簽財務'
            : '未滿 5 萬一關結案';

        if ($order->applicant?->role === UserRole::Manager) {
            $parts[] = '主管自提・自動跳關';
        }

        return implode(' · ', $parts);
    }
}
