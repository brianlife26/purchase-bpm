<?php

namespace App\Http\Controllers\Web;

use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\ErpSyncService;
use App\Services\PurchaseApprovalService;
use App\Services\PurchaseOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
     * 新增採購單頁與退回修改重送頁（?edit=ID 進入編輯重送模式）。
     */
    public function create(Request $request): View
    {
        $layout = $this->sharedLayoutData($request, 'create');
        /** @var User $user */
        $user = $layout['currentUser'];

        $editId = $request->query('edit');
        $editOrder = null;
        $lastRejectLog = null;
        $blocked = null;

        if ($editId !== null && $editId !== '') {
            $candidate = PurchaseOrder::query()
                ->with(['items', 'approvalLogs.actor'])
                ->find((int) $editId);

            if (
                $candidate === null
                || $candidate->status !== PurchaseOrderStatus::Rejected
                || Gate::forUser($user)->denies('resubmit', $candidate)
            ) {
                $blocked = [
                    'title' => '無法修改這張單據',
                    'sub' => '只有申請人本人可以修改被退回的單（403）。',
                ];
            } else {
                $editOrder = $candidate;
                $lastRejectLog = $candidate->approvalLogs
                    ->sortByDesc('id')
                    ->first(fn ($log): bool => $log->to_status === PurchaseOrderStatus::Rejected->value);
            }
        } elseif (Gate::forUser($user)->denies('create', PurchaseOrder::class)) {
            $blocked = [
                'title' => '財務主管不開放自行建單',
                'sub' => '財務主管自己的申請沒有人可以核准，所以展示中不開放建單（SoD）。',
            ];
        }

        // 整理表單預設明細列（驗證失敗回填 old 優先，其次為退回單既有明細，否則一列空白）
        $oldItems = $request->old('items');
        if (is_array($oldItems) && count($oldItems) > 0) {
            $initialItems = array_values(array_map(fn ($row): array => [
                'name' => (string) ($row['name'] ?? ''),
                'quantity' => $row['quantity'] ?? 1,
                'unit_price' => $row['unit_price'] ?? '',
            ], $oldItems));
        } elseif ($editOrder !== null) {
            $initialItems = $editOrder->items->map(fn ($item): array => [
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price == (int) $item->unit_price
                    ? (int) $item->unit_price
                    : (string) $item->unit_price,
            ])->values()->all();
        } else {
            $initialItems = [
                ['name' => '', 'quantity' => 1, 'unit_price' => ''],
            ];
        }

        return view('orders.create', array_merge($layout, [
            'editOrder' => $editOrder,
            'lastRejectLog' => $lastRejectLog,
            'blocked' => $blocked,
            'initialItems' => $initialItems,
        ]));
    }

    /**
     * 建立採購單並立即送審（嚴格無視前端總額，交由 PurchaseOrderService 以 BCMath 重算）。
     */
    public function store(Request $request, PurchaseOrderService $orderService): RedirectResponse
    {
        $user = $this->resolveCurrentUser($request);

        Gate::forUser($user)->authorize('create', PurchaseOrder::class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'attachments_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.name' => ['required', 'string', 'max:200'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ], [
            'title.required' => '請填寫採購事由。',
            'items.required' => '採購單至少須包含一筆品項明細。',
            'items.*.name.required' => '請填寫品項名稱與規格。',
            'items.*.quantity.min' => '品項數量須為正整數。',
            'items.*.unit_price.required' => '請填寫品項單價。',
            'items.*.unit_price.min' => '品項單價不得為負數。',
        ]);

        // 只傳入白名單欄位，嚴格忽略任何前端總額或小計欄位
        $order = $orderService->createAndSubmit($user, [
            'title' => $validated['title'],
            'attachments_count' => (int) ($validated['attachments_count'] ?? 0),
            'items' => $validated['items'],
        ]);

        $toast = $user->isManager()
            ? "已建立 {$order->order_no}，依職責分離自動直送財務主管複審"
            : "已建立採購申請單 {$order->order_no} 並送審";

        return redirect()
            ->route('web.orders.show', $order)
            ->with('toast', $toast);
    }

    /**
     * 退回單據由申請人修改並重新送審（修改說明必填，版次加一並重算簽核路線）。
     */
    public function resubmit(
        Request $request,
        PurchaseOrder $purchaseOrder,
        PurchaseOrderService $orderService
    ): RedirectResponse {
        $user = $this->resolveCurrentUser($request);

        Gate::forUser($user)->authorize('resubmit', $purchaseOrder);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'attachments_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'note' => ['required', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.name' => ['required', 'string', 'max:200'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ], [
            'title.required' => '請填寫採購事由。',
            'note.required' => '請填寫修改說明。',
            'items.required' => '採購單至少須包含一筆品項明細。',
            'items.*.name.required' => '請填寫品項名稱與規格。',
            'items.*.quantity.min' => '品項數量須為正整數。',
            'items.*.unit_price.required' => '請填寫品項單價。',
            'items.*.unit_price.min' => '品項單價不得為負數。',
        ]);

        try {
            $updated = $orderService->resubmit($purchaseOrder, $user, [
                'title' => $validated['title'],
                'attachments_count' => (int) ($validated['attachments_count'] ?? 0),
                'note' => $validated['note'],
                'items' => $validated['items'],
            ]);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return redirect()
                    ->route('web.orders.show', $purchaseOrder)
                    ->with('toast', $e->getMessage());
            }
            throw $e;
        }

        return redirect()
            ->route('web.orders.show', $updated)
            ->with('toast', "已完成修改並重新送審（第 {$updated->revision} 版），歷史簽核紀錄已完整保留");
    }

    /**
     * 單據詳情與簽核頁（統一走 PurchaseOrderPolicy::view，越權回傳 403 且不洩漏任何單據內容）。
     */
    public function show(Request $request, PurchaseOrder $purchaseOrder): View|Response
    {
        $layout = $this->sharedLayoutData($request, 'detail');
        /** @var User $user */
        $user = $layout['currentUser'];

        if (Gate::forUser($user)->denies('view', $purchaseOrder)) {
            return response()->view('orders.forbidden', $layout, 403);
        }

        $purchaseOrder->load(['items', 'applicant.department', 'department', 'approvalLogs.actor']);

        // 找出展示三角色中，業務部主管是否可承接本單初審（用於 SoD 一鍵切換提示）
        $salesManager = User::query()->where('email', 'lin@example.com')->first();
        $managerCanTake = $salesManager !== null
            && $purchaseOrder->department_id === $salesManager->department_id
            && $purchaseOrder->applicant_id !== $salesManager->id;

        // 判斷申請人是否為展示三角色之一（供退回單一鍵切換為申請人）
        $applicantDemoRoleKey = null;
        foreach (self::demoRoleDefinitions() as $key => $def) {
            if ($purchaseOrder->applicant?->email === $def['email']) {
                $applicantDemoRoleKey = $key;
                break;
            }
        }

        return view('orders.show', array_merge($layout, [
            'order' => $purchaseOrder,
            'canApprove' => Gate::forUser($user)->allows('approve', $purchaseOrder),
            'canResubmit' => $purchaseOrder->status === PurchaseOrderStatus::Rejected
                && Gate::forUser($user)->allows('resubmit', $purchaseOrder),
            'canRetryErp' => $purchaseOrder->status === PurchaseOrderStatus::Approved
                && $purchaseOrder->erp_sync_status === ErpSyncStatus::Failed
                && Gate::forUser($user)->allows('retryErp', $purchaseOrder),
            'isApplicant' => $purchaseOrder->applicant_id === $user->id,
            'needsFinance' => $purchaseOrder->routeIncludes(UserRole::Finance),
            'managerCanTake' => $managerCanTake,
            'applicantDemoRoleKey' => $applicantDemoRoleKey,
        ]));
    }

    /**
     * 核准採購單（委派 PurchaseApprovalService 執行交易行鎖與狀態機流轉）。
     */
    public function approve(
        Request $request,
        PurchaseOrder $purchaseOrder,
        PurchaseApprovalService $approvalService
    ): RedirectResponse {
        $user = $this->resolveCurrentUser($request);

        Gate::forUser($user)->authorize('approve', $purchaseOrder);

        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $approvalService->approve($purchaseOrder, $user, $validated['comment'] ?? null);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return redirect()
                    ->route('web.orders.show', $purchaseOrder)
                    ->with('toast', $e->getMessage());
            }
            throw $e;
        }

        $toast = $updated->status === PurchaseOrderStatus::Approved
            ? "核准結案，已拋轉入 ERP 系統，ERP 單號：{$updated->erp_po_no}"
            : '初審核准，已流轉至財務主管複審';

        return redirect()
            ->route('web.orders.show', $updated)
            ->with('toast', $toast);
    }

    /**
     * 退回採購單給原申請人修改（原因必填，永久寫入 Audit Log）。
     */
    public function reject(
        Request $request,
        PurchaseOrder $purchaseOrder,
        PurchaseApprovalService $approvalService
    ): RedirectResponse {
        $user = $this->resolveCurrentUser($request);

        Gate::forUser($user)->authorize('reject', $purchaseOrder);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => '請填寫退回原因，不可留空送出。',
        ]);

        try {
            $updated = $approvalService->reject($purchaseOrder, $user, $validated['reason']);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return redirect()
                    ->route('web.orders.show', $purchaseOrder)
                    ->with('toast', $e->getMessage());
            }
            throw $e;
        }

        return redirect()
            ->route('web.orders.show', $updated)
            ->with('toast', '已退回申請人修改，並記在簽核紀錄');
    }

    /**
     * 財務主管手動重新送出拋轉失敗的採購單至 ERP 系統（不分金額）。
     */
    public function retryErp(
        Request $request,
        PurchaseOrder $purchaseOrder,
        ErpSyncService $erpSyncService
    ): RedirectResponse {
        $user = $this->resolveCurrentUser($request);

        Gate::forUser($user)->authorize('retryErp', $purchaseOrder);

        try {
            $updated = $erpSyncService->retryFailedSync($purchaseOrder, $user);
        } catch (HttpException $e) {
            if ($e->getStatusCode() === 409) {
                return redirect()
                    ->route('web.orders.show', $purchaseOrder)
                    ->with('toast', $e->getMessage());
            }
            throw $e;
        }

        return redirect()
            ->route('web.orders.show', $updated)
            ->with('toast', "已重新送出至 ERP 系統，ERP 單號：{$updated->erp_po_no}");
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
