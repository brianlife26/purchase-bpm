@extends('layouts.app')

@section('title', '採購簽核列表')

@section('content')
    @php
        use App\Http\Controllers\Web\PurchaseOrderWebController;
        use App\Http\Controllers\Web\WebBaseController;
        use Illuminate\Support\Facades\Gate;
        use Illuminate\Support\Facades\Route;

        $filterOptions = [
            'all' => '全部',
            'mine' => '待我簽核',
            'pending' => '簽核中',
            'rejected' => '已退回',
            'approved' => '已核准結案',
        ];
    @endphp

    <div class="hint-strip" aria-live="polite">
        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <span>{{ $roleHint }}</span>
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">採購簽核中心</h1>
            <p class="page-desc">員工申請採購，部門主管核准；滿 NT$ 50,000 再由財務主管複審，核准後自動拋轉入 ERP 系統。</p>
            <div class="tech-tags" aria-label="技術架構">
                <span class="badge mono">Laravel 13</span>
                <span class="badge mono">PHP 8.4</span>
                <span class="badge mono">MySQL 8</span>
                <span class="badge mono">REST API /api/v1</span>
                <span class="badge mono">OpenAPI 3.1</span>
                <span class="badge">網頁與 API 共用同一套規則</span>
            </div>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="{{ Route::has('web.security-lab.index') ? route('web.security-lab.index') : '#' }}" class="btn btn-secondary">看系統如何擋下異常操作</a>
            @if($canCreateOrder)
                <a href="{{ Route::has('web.orders.create') ? route('web.orders.create') : '#' }}" class="btn btn-primary">＋ 新增採購單</a>
            @endif
        </div>
    </div>

    {{-- 四張 KPI 摘要卡 --}}
    <section class="kpi-grid" aria-label="摘要指標">
        <a
            href="{{ route('web.orders.index', array_filter(['filter' => 'mine', 'q' => $searchQuery])) }}"
            class="kpi-card kpi-focus"
            title="點擊只顯示待我簽核單據"
        >
            <div class="kpi-label">待我簽核單據（點擊篩選）</div>
            <div class="kpi-val num">{{ $kpi['pending_count'] }}</div>
            <div class="kpi-sub">
                {{ $currentUser->isEmployee() ? '一般員工無待簽核單據' : '點下方「檢視並簽核」即可體驗' }}
            </div>
        </a>

        <div class="kpi-card">
            <div class="kpi-label">待審採購總額</div>
            <div class="kpi-val num">{{ WebBaseController::formatTwd($kpi['pending_amount']) }}</div>
            <div class="kpi-sub">達 NT$ 50,000 自動流轉財務主管複審</div>
        </div>

        <div class="kpi-card">
            <div class="kpi-label">已結案並拋轉入 ERP 系統</div>
            <div class="kpi-val num">{{ $kpi['synced_count'] }}</div>
            <div class="kpi-sub">
                @if($kpi['sync_failed_count'] > 0)
                    另有 {{ $kpi['sync_failed_count'] }} 張已核准，但拋轉入 ERP 系統失敗，待財務主管重新送出
                @else
                    ERP 系統回傳單號，重複通知只記一次（HMAC・冪等 Webhook）
                @endif
            </div>
        </div>

        <div class="kpi-card">
            <div class="kpi-label">可見單據總數</div>
            <div class="kpi-val num">{{ $kpi['total_visible'] }}</div>
            <div class="kpi-sub">金額一律由系統重新計算，前端改不了（BCMath）</div>
        </div>
    </section>

    {{-- 採購單列表卡片 --}}
    <section class="card">
        <div class="card-header">
            <h2 class="card-title">採購申請單列表</h2>
            <div class="list-toolbar">
                <form method="GET" action="{{ route('web.orders.index') }}" style="display: flex; align-items: center; gap: 6px;">
                    @if($activeFilter !== 'all')
                        <input type="hidden" name="filter" value="{{ $activeFilter }}" />
                    @endif
                    <input
                        type="search"
                        name="q"
                        value="{{ $searchQuery }}"
                        class="search-input"
                        placeholder="搜尋單號、事由或申請人..."
                        aria-label="搜尋採購單"
                    />
                    <button type="submit" class="btn btn-sm btn-secondary">搜尋</button>
                </form>

                <div style="display: flex; gap: 6px; flex-wrap: wrap;" role="group" aria-label="篩選單據狀態">
                    @foreach($filterOptions as $key => $label)
                        @php $isActive = $activeFilter === $key; @endphp
                        <a
                            href="{{ route('web.orders.index', array_filter(['filter' => $key === 'all' ? null : $key, 'q' => $searchQuery])) }}"
                            class="btn btn-sm {{ $isActive ? 'btn-primary' : 'btn-secondary' }}"
                            aria-current="{{ $isActive ? 'page' : 'false' }}"
                        >
                            {{ $label }}
                        </a>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>單號</th>
                        <th class="col-title">採購事由與簽核路徑</th>
                        <th>申請人 / 部門</th>
                        <th style="text-align: right;">後端重算總額</th>
                        <th>簽核狀態</th>
                        <th>ERP 同步狀態</th>
                        <th style="text-align: right;">操作</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        @php
                            $sm = PurchaseOrderWebController::statusBadge($order->status);
                            $em = PurchaseOrderWebController::erpBadge($order);
                            $canApprove = Gate::forUser($currentUser)->allows('approve', $order);
                            $canResubmit = $order->status === \App\Enums\PurchaseOrderStatus::Rejected
                                && Gate::forUser($currentUser)->allows('resubmit', $order);
                            $detailUrl = Route::has('web.orders.show')
                                ? route('web.orders.show', ['purchaseOrder' => $order->id])
                                : '#';
                            $editUrl = Route::has('web.orders.create')
                                ? route('web.orders.create', ['edit' => $order->id])
                                : '#';
                        @endphp
                        <tr>
                            <td>
                                <a href="{{ $detailUrl }}" class="mono" style="font-weight: 700; color: var(--link); text-decoration: underline; text-underline-offset: 3px;">
                                    {{ $order->order_no }}
                                </a>
                                <div class="meta-note" style="margin-top: 2px;">{{ $order->created_at?->format('Y-m-d H:i') }}</div>
                            </td>
                            <td class="col-title">
                                <div style="font-weight: 600;">{{ $order->title }}</div>
                                <div class="meta-note" style="margin-top: 3px;">{{ PurchaseOrderWebController::routeSummaryText($order) }}</div>
                            </td>
                            <td>
                                <div style="font-weight: 600;">{{ $order->applicant?->name }}</div>
                                <div class="meta-note">{{ $order->department?->name }}</div>
                            </td>
                            <td style="text-align: right; font-weight: 700; font-size: 14.5px;" class="num">
                                {{ WebBaseController::formatTwd($order->total_amount) }}
                            </td>
                            <td>
                                <span class="badge {{ $sm['class'] }}">{{ $sm['label'] }}</span>
                            </td>
                            <td>
                                @if($em['class'] !== '')
                                    <span class="badge {{ $em['class'] }}">{{ $em['label'] }}</span>
                                @else
                                    <span class="meta-note">{{ $em['label'] }}</span>
                                @endif
                            </td>
                            <td style="text-align: right;">
                                @if($canResubmit)
                                    <a href="{{ $editUrl }}" class="btn btn-sm btn-primary">修改並重送 →</a>
                                @elseif($canApprove)
                                    <a href="{{ $detailUrl }}" class="btn btn-sm btn-primary">檢視並簽核 →</a>
                                @else
                                    <a href="{{ $detailUrl }}" class="btn btn-sm btn-secondary">查看詳情 →</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <strong>目前篩選條件下沒有符合的採購單</strong>
                                    <div style="margin-bottom: 14px;">
                                        你可以清除篩選條件查看全部單據{{ $canCreateOrder ? '，或立即新增一筆採購申請' : '' }}。
                                    </div>
                                    <div style="display: inline-flex; gap: 8px; flex-wrap: wrap;">
                                        <a href="{{ route('web.orders.index') }}" class="btn btn-sm btn-secondary">顯示全部單據</a>
                                        @if($canCreateOrder)
                                            <a href="{{ Route::has('web.orders.create') ? route('web.orders.create') : '#' }}" class="btn btn-sm btn-primary">＋ 新增採購單</a>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($orders->hasPages())
            <div class="card-body" style="border-top: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; gap: 10px;">
                <span class="meta-note">使用游標分頁（Cursor Pagination），避免深層 OFFSET 效能衰退</span>
                <div style="display: flex; gap: 8px;">
                    @if($orders->previousPageUrl())
                        <a href="{{ $orders->previousPageUrl() }}" class="btn btn-sm btn-secondary">← 上一頁</a>
                    @endif
                    @if($orders->nextPageUrl())
                        <a href="{{ $orders->nextPageUrl() }}" class="btn btn-sm btn-primary">下一頁 →</a>
                    @endif
                </div>
            </div>
        @endif
    </section>

    {{-- 底部即時 SQL 效能條與 10 萬筆 EXPLAIN 展開卡（F12） --}}
    <section class="telemetry-bar" aria-label="SQL 查詢效能監測" x-data="{ explainOpen: false }">
        <div class="telemetry-top">
            <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <strong>10 萬筆資料，列表照樣秒開</strong>
                <span class="badge badge-dark">SQL 效能實測</span>
                <span>共執行 <strong class="mono">{{ $telemetry['sql_count'] }}</strong> 條 SQL（<strong>零 N+1</strong>）</span>
                <span>｜ 查詢耗時 <strong class="mono">{{ number_format($telemetry['sql_time_ms'], 2) }} ms</strong></span>
                <span>｜ 命中複合索引 <code class="mono">{{ $telemetry['index_name'] }}</code></span>
            </div>
            <button
                type="button"
                class="btn btn-sm btn-secondary"
                @click="explainOpen = !explainOpen"
                :aria-expanded="String(explainOpen)"
                aria-controls="explainPanel"
                x-text="explainOpen ? '收合 EXPLAIN 對比 ▲' : '展開 10 萬筆 EXPLAIN 對比 ▼'"
            >
                展開 10 萬筆 EXPLAIN 對比 ▼
            </button>
        </div>

        <div class="telemetry-panel" id="explainPanel" x-show="explainOpen" x-cloak>
            <div style="grid-column: 1 / -1; font-size: 12.5px; color: var(--ink-muted);">
                線上展示環境保留 8 筆劇本單據方便體驗；下方為本機 Docker MySQL 8 寫入 100,008 筆資料之 <code class="mono">EXPLAIN</code> 與 <code class="mono">EXPLAIN ANALYZE</code> 真實實測對比（腳本：<code class="mono">scripts/benchmark_explain.php</code>）。
            </div>
            <div class="explain-card explain-bad">
                <div class="explain-title">優化前（無複合索引 ＋ OFFSET 50000）</div>
                <pre class="code-box">type: ALL | key: NULL
rows: 99,687（實掃 100,008 筆） | Extra: Using where; Using filesort
EXPLAIN ANALYZE: 147 ms ｜ PHP 5 次查詢中位數: 106.19 ms</pre>
            </div>
            <div class="explain-card explain-good">
                <div class="explain-title">優化後（複合索引 idx_dept_status_created ＋ 游標分頁）</div>
                <pre class="code-box">type: range | key: idx_dept_status_created
Extra: Using index condition; Backward index scan（零 filesort，實取 20 筆）
EXPLAIN ANALYZE: 0.51 ms ｜ PHP 5 次查詢中位數: 2.56 ms（快約 41 倍）</pre>
            </div>
        </div>
    </section>
@endsection
