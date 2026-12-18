@extends('layouts.app')

@section('title', '系統架構與規格總覽')

@section('content')
    @php
        $passCount = count(array_filter($gates, fn ($g) => $g[4] === 'PASS'));
    @endphp

    <div class="page-header">
        <div>
            <h1 class="page-title">系統架構與規格總覽</h1>
            <p class="page-desc">30 秒掌握雙入口分層、核心資料模型、設計決策與 12 項上線品質檢核（完整文件收錄於版本庫）</p>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="https://github.com/brianlife26/purchase-bpm" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">GitHub 原始碼 ↗</a>
            <a href="{{ url('/docs/api') }}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary">開啟 OpenAPI 3.1 文件 ↗</a>
            <a href="{{ route('web.security-lab.index') }}" class="btn btn-primary">前往系統防護與演練 →</a>
        </div>
    </div>

    {{-- (1) 技術棧總覽標籤 --}}
    <section class="stack-tags" aria-label="技術棧總覽">
        <span class="stack-tag mono">Laravel 13</span>
        <span class="stack-tag mono">PHP 8.4</span>
        <span class="stack-tag mono">MySQL 8</span>
        <span class="stack-tag mono">Docker Compose</span>
        <span class="stack-tag mono">PHPUnit</span>
        <span class="stack-tag mono">Scramble OpenAPI 3.1</span>
        <span class="stack-tag mono">Blade + Tailwind v4 + Alpine</span>
    </section>

    {{-- (2) 雙入口分層架構圖 --}}
    <section class="card" style="margin-bottom: 20px;">
        <div class="card-header">
            <h2 class="card-title">雙入口分層架構與 Phase 2 / 3 擴充介面</h2>
            <span class="badge badge-dark">單一 Repo 雙入口設計</span>
        </div>
        <div class="card-body">
            <div class="arch-grid-3">
                <div class="arch-box">
                    <span class="badge" style="align-self: flex-start;">Layer 01 · 入口層</span>
                    <strong style="font-size: 14.5px; margin-top: 2px;">Dual Entry（Web ＋ API）</strong>
                    <ul style="color: var(--ink-secondary);">
                        <li>Web 管理後台（Blade ＋ Tailwind v4）</li>
                        <li>RESTful API（<code class="mono">/api/v1/*</code>）</li>
                        <li>Scramble 互動規格（<code class="mono">/docs/api</code>）</li>
                    </ul>
                </div>

                <div class="arch-box core">
                    <span class="badge" style="align-self: flex-start; background: transparent; color: var(--primary-ink); border-color: currentColor;">Layer 02 · 共用核心層</span>
                    <strong style="font-size: 14.5px; margin-top: 2px;">Shared Services &amp; Policies</strong>
                    <ul style="color: var(--primary-ink);">
                        <li><code class="mono">PurchaseApprovalService</code> 統一業務邏輯</li>
                        <li>RBAC ＋ 職責分離（SoD）Policy 攔截</li>
                        <li><code class="mono">BCMath</code> 精確重算 ＋ <code class="mono">lockForUpdate()</code></li>
                    </ul>
                </div>

                <div class="arch-box future">
                    <span class="badge" style="align-self: flex-start;">Layer 03 · 非同步擴充槽</span>
                    <strong style="font-size: 14.5px; margin-top: 2px;">Phase 2 / 3 企業整合介面</strong>
                    <ul style="color: var(--ink-secondary);">
                        <li><code class="mono">DB::afterCommit</code> 零阻塞事件解耦</li>
                        <li>Phase 2：採購規章 AI 合規風險預審欄位</li>
                        <li>Phase 3：外部推播通知與 ERP 每日自動對帳</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    {{-- (3) 7 張核心資料表關聯與簽核狀態機流向 --}}
    <div class="detail-grid" style="margin-bottom: 20px;">
        <section class="card">
            <div class="card-header">
                <h2 class="card-title">7 張核心資料表設計</h2>
                <span class="badge">嚴控表數・高內聚</span>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>資料表</th>
                            <th>核心職責與關鍵欄位</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td class="mono" style="font-weight: 700;">departments</td><td>部門主檔（業務、研發、財務），用於跨部門 IDOR 隔離</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">users</td><td>綁定 <code class="mono">department_id</code> 與角色權限（展示區提供 3 種簽核角色切換，資料庫另保留系統管理員 <code class="mono">admin</code>）</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">purchase_orders</td><td>採購主單：<code class="mono">DECIMAL(12,2)</code>、狀態機、<code class="mono">erp_po_no</code>、<code class="mono">erp_sync_status</code>（pending／synced／failed，與簽核狀態分開）、<code class="mono">approval_route</code>（送審時依規則算出的簽核路線）與 Phase 2 AI 預留欄位</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">purchase_order_items</td><td>採購明細（品名、數量、單價），供後端 <code class="mono">BCMath</code> 確定性重算</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">approval_rules</td><td>核決權限表：<code class="mono">step_order</code>、<code class="mono">approver_role</code>、<code class="mono">min_amount</code>（例：滿 NT$ 50,000 加簽財務主管），改門檻不用改程式</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">approval_logs</td><td>不可竄改的簽核紀錄（Audit Log）表：送審、退回原因、重送版次與簽核路線、ERP 拋轉</td></tr>
                        <tr><td class="mono" style="font-weight: 700;">webhook_events</td><td>ERP 外部回呼冪等表（<code class="mono">event_id UNIQUE</code> 防重複入帳）</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card">
            <div class="card-header">
                <h2 class="card-title">簽核狀態機與動態路由流向</h2>
                <span class="badge">SoD 禁止自審</span>
            </div>
            <div class="card-body">
                <div class="state-flow">
                    <div class="state-row">
                        <span class="badge">未滿 NT$ 50,000</span>
                        <span>草稿 → <strong>部門主管</strong> → <strong>核准結案</strong> → 拋轉 ERP</span>
                    </div>
                    <div class="state-row">
                        <span class="badge badge-blue">達 NT$ 50,000</span>
                        <span>草稿 → <strong>部門主管</strong> → <strong>財務主管複審</strong> → 核准結案 → 拋轉 ERP</span>
                    </div>
                    <div class="state-row">
                        <span class="badge badge-dark">部門主管自提</span>
                        <span>草稿 → <em>（依 SoD 自動跳過自審）</em> → <strong>直送財務主管複審</strong></span>
                    </div>
                    <div class="state-row">
                        <span class="badge badge-red">任一關退回修改</span>
                        <span>待審 → <strong>已退回</strong> → 申請人補件重送（歷史 Audit Log 完整保留）</span>
                    </div>
                </div>
            </div>
        </section>
    </div>

    {{-- (4) 4 條關鍵架構取捨 --}}
    <div class="page-header" style="margin-top: 8px; margin-bottom: 14px;">
        <div>
            <h2 class="page-title" style="font-size: 18px;">4 條關鍵架構取捨（為什麼這樣設計？）</h2>
            <p class="page-desc">針對企業實戰痛點所做出的確定性工程取捨</p>
        </div>
    </div>

    <section class="decision-grid" style="margin-bottom: 24px;">
        <article class="decision-card">
            <span class="badge badge-dark">決策 01 · 雙入口架構</span>
            <h3>為何採單一 Repo 雙入口而非硬拆 SPA？</h3>
            <p>Web 與 <code class="mono">/api/v1</code> 共用同一層 Service 與 Policy，零重複業務邏輯；單站部署，免跨網域（CORS）與雙機維運成本，且日後可無縫對接手機 App 或 React/Vue 前端。</p>
        </article>
        <article class="decision-card">
            <span class="badge badge-dark">決策 02 · 帳務精度</span>
            <h3>為何禁用浮點數並強制後端 BCMath 重算？</h3>
            <p>二進位浮點數易產生財務尾差，且前端總額不可信；資料庫鎖定 <code class="mono">DECIMAL(12,2)</code>、PHP 一律用 <code class="mono">BCMath</code> 由明細重算，徹底封死改價繞過財務關漏洞。</p>
        </article>
        <article class="decision-card">
            <span class="badge badge-dark">決策 03 · 高併發一致</span>
            <h3>為何簽核必包 Transaction ＋ lockForUpdate()？</h3>
            <p>防止主管網路卡頓 1 秒內連點兩次或雙開分頁造成狀態機競態條件；透過 InnoDB 行鎖讓第二筆請求安全回傳 <code class="mono">409 Conflict</code>，零重複入帳。</p>
        </article>
        <article class="decision-card">
            <span class="badge badge-dark">決策 04 · 資料庫調校</span>
            <h3>為何採複合索引最左前綴 ＋ 游標分頁？</h3>
            <p>對齊 10 萬筆大表查詢場景，以 <code class="mono">(department_id, status, created_at)</code> 消除全表掃描與 <code class="mono">Using filesort</code>，並以游標分頁避開深層 <code class="mono">OFFSET</code> 卡頓。</p>
        </article>
    </section>

    {{-- (5) 上線品質與資安檢查清單（12 項） --}}
    <div class="page-header" style="margin-top: 10px;">
        <div>
            <h2 class="page-title" style="font-size: 19px;">上線品質與資安檢查清單（12 項硬閘門）</h2>
            <p class="page-desc">依正規發版標準逐項驗證：每項皆具可查驗之測試與設定證據（Production Readiness Checklist）</p>
        </div>
        <span class="badge {{ $passCount === 12 ? 'badge-green' : 'badge-amber' }}">
            檢核進度：{{ $passCount }} / 12 已驗證 PASS
        </span>
    </div>

    <section class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>檢查面向</th>
                        <th>檢核項目（共 12 項）</th>
                        <th>實測依據與說明</th>
                        <th>結果</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($gates as [$id, $group, $title, $evidence, $status])
                        <tr>
                            <td style="font-weight: 600; color: var(--ink-muted); white-space: nowrap;">{{ $group }}</td>
                            <td style="font-weight: 700;">{{ $id }}. {{ $title }}</td>
                            <td style="font-size: 13px; color: var(--ink-secondary);">{{ $evidence }}</td>
                            <td>
                                <span class="badge {{ $status === 'PASS' ? 'badge-green' : 'badge-amber' }} mono">{{ $status }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
