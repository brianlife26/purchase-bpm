@extends('layouts.app')

@section('title', "採購單詳情 {$order->order_no}")

@section('content')
    @php
        use App\Enums\ErpSyncStatus;
        use App\Enums\PurchaseOrderStatus;
        use App\Enums\UserRole;
        use App\Http\Controllers\Web\PurchaseOrderWebController;
        use App\Http\Controllers\Web\WebBaseController;
        use Illuminate\Support\Facades\Route;

        $sm = PurchaseOrderWebController::statusBadge($order->status);
        $isHighAmount = bccomp((string) $order->total_amount, '50000.00', 2) >= 0;
        $isManagerApplicant = $order->applicant?->role === UserRole::Manager;
        $erpFailed = $order->status === PurchaseOrderStatus::Approved && $order->erp_sync_status === ErpSyncStatus::Failed;

        // 四階段進度軸樣式判定
        $step2Cls = $isManagerApplicant
            ? 'done'
            : ($order->status === PurchaseOrderStatus::PendingManager
                ? 'current'
                : (in_array($order->status, [PurchaseOrderStatus::PendingFinance, PurchaseOrderStatus::Approved], true)
                    ? 'done'
                    : ($order->status === PurchaseOrderStatus::Rejected ? 'rejected' : '')));

        $step3Cls = (! $needsFinance && $order->status === PurchaseOrderStatus::Approved)
            ? 'done'
            : ($order->status === PurchaseOrderStatus::PendingFinance
                ? 'current'
                : ($order->status === PurchaseOrderStatus::Approved ? 'done' : ''));

        $step4Cls = $erpFailed
            ? 'rejected'
            : ($order->status === PurchaseOrderStatus::Approved ? 'done' : '');

        $selfPath = route('web.orders.show', $order, false);
        $editUrl = Route::has('web.orders.create')
            ? route('web.orders.create', ['edit' => $order->id])
            : '#';

        $logsDesc = $order->approvalLogs->sortByDesc('id')->values();
        $roleLabelMap = [
            'employee' => '一般員工',
            'manager' => '部門主管',
            'finance' => '財務主管',
            'admin' => '系統管理員',
            'system' => '系統',
        ];
    @endphp

    <div
        x-data="{
            openApprove() {
                const d = document.getElementById('approveDialog');
                if (d && typeof d.showModal === 'function') d.showModal();
            },
            closeApprove() {
                const d = document.getElementById('approveDialog');
                if (d && d.open) d.close();
            },
            openReject() {
                const d = document.getElementById('rejectDialog');
                if (d && typeof d.showModal === 'function') d.showModal();
            },
            closeReject() {
                const d = document.getElementById('rejectDialog');
                if (d && d.open) d.close();
            }
        }"
        x-init="@if($errors->has('reason')) $nextTick(() => openReject()) @endif"
    >
        {{-- 頁首與金額總覽 --}}
        <div class="page-header">
            <div>
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <a href="{{ route('web.orders.index') }}" class="btn btn-sm btn-secondary">← 返回列表</a>
                    <span class="mono" style="font-size: 13.5px; font-weight: 700; color: var(--ink-muted);">{{ $order->order_no }}</span>
                    <span class="badge {{ $sm['class'] }}">{{ $sm['label'] }}</span>
                    @if($order->erp_po_no)
                        <span class="badge badge-green mono">
                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                            已同步 ERP 單號：{{ $order->erp_po_no }}
                        </span>
                    @elseif($erpFailed)
                        <span class="badge badge-red">拋轉失敗・待財務主管重新送出</span>
                    @endif
                </div>
                <h1 class="page-title" style="margin-top: 10px;">{{ $order->title }}</h1>
            </div>
            <div style="text-align: right;">
                <div style="font-size: 12.5px; color: var(--ink-muted); font-weight: 600;">系統重新計算的總額（BCMath）</div>
                <div class="num" style="font-size: 28px; font-weight: 700; color: var(--primary); letter-spacing: -0.02em;">
                    {{ WebBaseController::formatTwd($order->total_amount) }}
                </div>
            </div>
        </div>

        {{-- 四階段進度軸 --}}
        <section class="stepper" aria-label="簽核進度軸">
            <div class="step-item done">
                <div class="step-num">STEP 01</div>
                <div class="step-title">起草並送審</div>
                <div class="step-meta">{{ $order->applicant?->name }} · {{ $order->department?->name }}（第 {{ $order->revision }} 版）</div>
            </div>

            <div class="step-item {{ $step2Cls }}">
                <div class="step-num">STEP 02</div>
                <div class="step-title">部門主管初審</div>
                <div class="step-meta">{{ $isManagerApplicant ? '主管自提・自動跳關升級' : '檢核預算與合理性' }}</div>
            </div>

            <div class="step-item {{ $step3Cls }}">
                <div class="step-num">STEP 03</div>
                <div class="step-title">財務主管複審</div>
                <div class="step-meta">
                    @if($isHighAmount)
                        已達 NT$ 50,000 門檻（必簽）
                    @elseif($needsFinance)
                        主管自己申請，改由財務複審（SoD）
                    @else
                        未滿 NT$ 50,000（免財務關）
                    @endif
                </div>
            </div>

            <div class="step-item {{ $step4Cls }}">
                <div class="step-num">STEP 04</div>
                <div class="step-title">核准並拋轉入 ERP 系統</div>
                <div class="step-meta">
                    @if($order->erp_po_no)
                        ERP 單號 {{ $order->erp_po_no }}
                    @elseif($erpFailed)
                        拋轉失敗・待財務主管重新送出
                    @else
                        核准後自動拋轉
                    @endif
                </div>
            </div>
        </section>

        {{-- 情境操作與權限橫幅 --}}
        @if($canApprove)
            <section class="banner banner-action">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                        輪到你簽核此單據
                    </div>
                    <div class="banner-sub">
                        @if($currentUser->isManager())
                            {{ $needsFinance
                                ? '因本單已達 NT$ 50,000，核准後將自動流轉至第二關「財務主管複審」。'
                                : '本單未滿 NT$ 50,000，核准後直接結案，並拋轉入 ERP 系統。' }}
                        @else
                            核准後結案，系統自動拋轉入 ERP 系統並取回 ERP 單號（afterCommit・Webhook）。
                        @endif
                    </div>
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <button type="button" class="btn btn-danger-outline" @click="openReject()">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        退回修改
                    </button>
                    <button type="button" class="btn btn-primary" @click="openApprove()">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                        核准此單據
                    </button>
                </div>
            </section>
        @elseif($order->status->isPending() && $isApplicant)
            <section class="banner banner-sod">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        申請人不能核准自己的單（SoD）
                    </div>
                    <div class="banner-sub">就算直接呼叫 API 也會被擋（<code class="mono">403</code>）。</div>
                </div>
                @if($order->status === PurchaseOrderStatus::PendingFinance)
                    <form method="POST" action="{{ route('web.demo.switch-role') }}">
                        @csrf
                        <input type="hidden" name="role" value="finance" />
                        <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                        <button type="submit" class="btn btn-primary">一鍵切換為「財務主管」完成複審</button>
                    </form>
                @elseif($managerCanTake)
                    <form method="POST" action="{{ route('web.demo.switch-role') }}">
                        @csrf
                        <input type="hidden" name="role" value="manager" />
                        <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                        <button type="submit" class="btn btn-primary">一鍵切換為「部門主管」簽核此單</button>
                    </form>
                @endif
            </section>
        @elseif($order->status === PurchaseOrderStatus::PendingManager)
            <section class="banner banner-sod">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        等待{{ $order->department?->name }}主管初審
                    </div>
                    <div class="banner-sub">
                        {{ $managerCanTake ? '目前關卡不由你簽核。' : "目前關卡不由你簽核（展示環境頁頂未切換至{$order->department?->name}主管）。" }}
                    </div>
                </div>
                @if($managerCanTake)
                    <form method="POST" action="{{ route('web.demo.switch-role') }}">
                        @csrf
                        <input type="hidden" name="role" value="manager" />
                        <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                        <button type="submit" class="btn btn-primary">一鍵切換為「部門主管」簽核此單</button>
                    </form>
                @endif
            </section>
        @elseif($order->status === PurchaseOrderStatus::PendingFinance)
            <section class="banner banner-sod">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        等待財務主管複審
                    </div>
                    <div class="banner-sub">此單已進入財務複審，目前關卡不由你簽核。</div>
                </div>
                <form method="POST" action="{{ route('web.demo.switch-role') }}">
                    @csrf
                    <input type="hidden" name="role" value="finance" />
                    <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                    <button type="submit" class="btn btn-primary">一鍵切換為「財務主管」完成複審</button>
                </form>
            </section>
        @elseif($order->status === PurchaseOrderStatus::Rejected && $canResubmit)
            <section class="banner banner-danger">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                        單據已退回，請修改後重送
                    </div>
                    <div class="banner-sub">修改前後的差異會記在右側的簽核紀錄（Audit Log），舊紀錄不會被覆蓋。</div>
                </div>
                <a href="{{ $editUrl }}" class="btn btn-primary">修改並重新送審</a>
            </section>
        @elseif($order->status === PurchaseOrderStatus::Rejected)
            <section class="banner banner-danger">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                        單據已退回，等待申請人修改
                    </div>
                    <div class="banner-sub">只有申請人本人可以修改並重送，簽核人無法代為重送。</div>
                </div>
                @if($applicantDemoRoleKey)
                    <form method="POST" action="{{ route('web.demo.switch-role') }}">
                        @csrf
                        <input type="hidden" name="role" value="{{ $applicantDemoRoleKey }}" />
                        <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                        <button type="submit" class="btn btn-primary">一鍵切換為申請人「{{ $order->applicant?->name }}」修改</button>
                    </form>
                @endif
            </section>
        @elseif($erpFailed)
            <section class="banner banner-danger">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        已核准，但拋轉入 ERP 系統失敗
                    </div>
                    <div class="banner-sub">
                        @if($canRetryErp)
                            系統已自動重試 {{ $order->erp_attempts }} 次，最後錯誤是「{{ $order->erp_last_error ?: '未記錄' }}」。核准結果有效，請確認 ERP 系統恢復後重新送出。
                        @else
                            核准結果有效，財務主管會重新送出，你不需要做任何事。
                        @endif
                    </div>
                </div>
                @if($canRetryErp)
                    <form method="POST" action="{{ route('web.orders.erp-retry', $order) }}">
                        @csrf
                        <button type="submit" class="btn btn-primary">
                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                            重新送出至 ERP 系統
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ route('web.demo.switch-role') }}">
                        @csrf
                        <input type="hidden" name="role" value="finance" />
                        <input type="hidden" name="redirect_to" value="{{ $selfPath }}" />
                        <button type="submit" class="btn btn-secondary">一鍵切換為「財務主管」處理</button>
                    </form>
                @endif
            </section>
        @elseif($order->status === PurchaseOrderStatus::Approved)
            <section class="banner banner-success">
                <div>
                    <div class="banner-title">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                        已核准結案，並已拋轉入 ERP 系統完成立帳
                    </div>
                    <div class="banner-sub">
                        ERP 單號：<strong class="mono">{{ $order->erp_po_no }}</strong>（冪等 Webhook），明細已鎖定、不能再改。
                    </div>
                </div>
                <a href="{{ Route::has('web.security-lab.index') ? route('web.security-lab.index') : '#' }}" class="btn btn-secondary">看系統如何擋下重複送出 →</a>
            </section>
        @endif

        {{-- 雙欄主內容：左明細 ＋ 右簽核紀錄時間軸 --}}
        <div class="detail-grid">
            <div style="display: flex; flex-direction: column; gap: 16px;">
                <section class="card">
                    <div class="card-header">
                        <h2 class="card-title">採購明細項目</h2>
                        <span class="badge">
                            @if($order->status === PurchaseOrderStatus::Rejected)
                                已退回・僅申請人可修改
                            @else
                                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                送審中或已結案・明細鎖定
                            @endif
                        </span>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>品項規格</th>
                                    <th style="text-align: right;">數量</th>
                                    <th style="text-align: right;">單價</th>
                                    <th style="text-align: right;">小計（BCMath）</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($order->items as $item)
                                    <tr>
                                        <td style="font-weight: 600;">{{ $item->name }}</td>
                                        <td style="text-align: right;" class="num">{{ $item->quantity }}</td>
                                        <td style="text-align: right;" class="num">{{ WebBaseController::formatTwd($item->unit_price) }}</td>
                                        <td style="text-align: right; font-weight: 700;" class="num">{{ WebBaseController::formatTwd($item->subtotal) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-body" style="border-top: 1px solid var(--border); background: var(--surface-subtle); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <span style="font-size: 13px; color: var(--ink-secondary);">檢附報價單附件：<strong>{{ $order->attachments_count }} 份</strong></span>
                        <div style="font-size: 15.5px; font-weight: 700;">總計：<span class="num">{{ WebBaseController::formatTwd($order->total_amount) }}</span></div>
                    </div>
                </section>

                <div class="card" style="padding: 14px 16px; font-size: 13px; color: var(--ink-secondary);">
                    <strong>系統把關</strong>：金額重算（<code class="mono">BCMath</code>）｜ 同時按兩次核准只算一次（<code class="mono">transaction</code>・<code class="mono">lockForUpdate</code>）｜ 網頁和 API 用同一套規則（<code class="mono">/api/v1</code>）
                </div>
            </div>

            {{-- 右側不可竄改簽核紀錄時間軸 --}}
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">簽核紀錄（Audit Log）</h2>
                    <span class="badge">{{ $logsDesc->count() }} 筆紀錄</span>
                </div>
                <div class="card-body">
                    <ul class="timeline">
                        @foreach($logsDesc as $idx => $log)
                            @php
                                $actorDisplay = $log->actor
                                    ? $log->actor->name.'（'.($roleLabelMap[$log->actor_role] ?? $log->actor_role).'）'
                                    : ($log->action === \App\Enums\ApprovalAction::ErpFailed ? 'ERP 拋轉服務' : 'ERP 系統');
                                $meta = is_array($log->meta) ? $log->meta : [];
                                $beforeAmount = $meta['before']['total_amount'] ?? null;
                                $afterAmount = $meta['after']['total_amount'] ?? null;
                                $beforeRoute = $meta['before']['route'] ?? null;
                                $afterRoute = $meta['after']['route'] ?? null;
                                $formatRoute = fn (array $r): string => implode(' → ', array_map(fn ($k) => $roleLabelMap[$k] ?? $k, $r));
                            @endphp
                            <li class="{{ $idx === 0 ? 'latest' : '' }}">
                                <div style="display: flex; justify-content: space-between; gap: 8px; align-items: baseline;">
                                    <strong style="font-size: 13.5px;">{{ $log->action->label() }}</strong>
                                    <span class="mono" style="font-size: 12px; color: var(--ink-muted);">{{ $log->created_at?->format('Y-m-d H:i') }}</span>
                                </div>
                                <div style="font-size: 12.5px; color: var(--ink-secondary); margin-top: 2px;">{{ $actorDisplay }}</div>
                                @if($log->comment)
                                    <div class="timeline-comment">{{ $log->comment }}</div>
                                @endif
                                @if($beforeAmount !== null && $afterAmount !== null && $beforeAmount !== $afterAmount)
                                    <div class="meta-note" style="margin-top: 4px;">
                                        金額異動：{{ WebBaseController::formatTwd($beforeAmount) }} → {{ WebBaseController::formatTwd($afterAmount) }}
                                    </div>
                                @endif
                                @if(is_array($beforeRoute) && is_array($afterRoute) && $beforeRoute !== $afterRoute)
                                    <div class="meta-note" style="margin-top: 2px;">
                                        簽核路線：{{ $formatRoute($beforeRoute) }} 改為 {{ $formatRoute($afterRoute) }}
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        </div>

        {{-- 核准確認彈窗 --}}
        @if($canApprove)
            <dialog class="app-dialog" id="approveDialog" aria-labelledby="approveDialogTitle" @click="if ($event.target === $el) closeApprove()">
                <div class="dialog-header">
                    <strong id="approveDialogTitle" style="font-size: 15px;">確認核准此採購單</strong>
                    <button type="button" class="btn btn-sm btn-secondary" @click="closeApprove()" aria-label="關閉視窗">✕</button>
                </div>
                <form
                    method="POST"
                    action="{{ route('web.orders.approve', $order) }}"
                    x-data="{ submitting: false }"
                    @submit="if (submitting) { $event.preventDefault(); return; } submitting = true"
                >
                    @csrf
                    <div class="dialog-body">
                        <div style="padding: 12px 14px; border-radius: 8px; background: var(--surface-subtle); border: 1px solid var(--border); margin-bottom: 14px; font-size: 13px;">
                            <div>單號：<strong class="mono">{{ $order->order_no }}</strong> ｜ 核定金額：<strong class="num">{{ WebBaseController::formatTwd($order->total_amount) }}</strong></div>
                            <div style="margin-top: 4px; color: var(--ink-secondary);">
                                {{ ($currentUser->isManager() && $needsFinance)
                                    ? '核准後將流轉至「財務主管複審」。'
                                    : '核准後立即結案，並拋轉入 ERP 系統立帳。' }}
                            </div>
                        </div>
                        <div class="field">
                            <label for="approveComment">簽核意見（選填，會記在簽核紀錄）</label>
                            <textarea id="approveComment" name="comment" class="textarea" rows="3" placeholder="例如：符合部門年度預算，請依規格辦理採購。"></textarea>
                        </div>
                    </div>
                    <div class="dialog-footer">
                        <button type="button" class="btn btn-secondary" @click="closeApprove()">取消</button>
                        <button type="submit" class="btn btn-primary" :disabled="submitting" x-text="submitting ? '核准處理中...' : '確認核准'">確認核准</button>
                    </div>
                </form>
            </dialog>

            {{-- 退回原因必填彈窗 --}}
            <dialog class="app-dialog" id="rejectDialog" aria-labelledby="rejectDialogTitle" @click="if ($event.target === $el) closeReject()">
                <div class="dialog-header">
                    <strong id="rejectDialogTitle" style="font-size: 15px;">退回採購單給申請人修改</strong>
                    <button type="button" class="btn btn-sm btn-secondary" @click="closeReject()" aria-label="關閉視窗">✕</button>
                </div>
                <form
                    method="POST"
                    action="{{ route('web.orders.reject', $order) }}"
                    x-data="{ submitting: false }"
                    @submit="if (submitting) { $event.preventDefault(); return; } submitting = true"
                >
                    @csrf
                    <div class="dialog-body">
                        <div class="field">
                            <label for="rejectReason">退回原因（必填，會永久記在簽核紀錄）</label>
                            <textarea
                                id="rejectReason"
                                name="reason"
                                class="textarea @error('reason') is-error @enderror"
                                rows="3"
                                required
                                placeholder="請明確說明需補充的規格、報價單或修改項目..."
                            >{{ old('reason') }}</textarea>
                            @error('reason')
                                <div class="field-error">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                    <div class="dialog-footer">
                        <button type="button" class="btn btn-secondary" @click="closeReject()">取消</button>
                        <button type="submit" class="btn btn-primary" :disabled="submitting" x-text="submitting ? '退回處理中...' : '確認退回'">確認退回</button>
                    </div>
                </form>
            </dialog>
        @endif
    </div>
@endsection
