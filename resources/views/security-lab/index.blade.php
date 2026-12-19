@extends('layouts.app')

@section('title', '系統防護與異常演練中心')

@section('content')
    <div
        x-data="{
            running: { tamper: false, race: false, webhook: false, idor: false },
            outputs: {},
            badges: {},
            csrf: document.querySelector('meta[name=csrf-token]')?.content || '',
            async runScenario(type) {
                this.running[type] = true;
                try {
                    const res = await fetch(`/security-lab/run/${type}`, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': this.csrf,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    const data = await res.json();
                    const ts = new Date().toLocaleTimeString('zh-TW', { hour12: false });
                    this.outputs[type] = `[演練時間 ${ts}]\n` + (data.output || JSON.stringify(data, null, 2));
                    this.badges[type] = data.badge || '驗證完成';
                    window.dispatchEvent(new CustomEvent('bpm-toast', { detail: { message: '已實打後端完成防禦演練並更新結果' } }));
                } catch (err) {
                    this.outputs[type] = '演練呼叫失敗：' + String(err);
                } finally {
                    this.running[type] = false;
                }
            },
            async runAll() {
                for (const key of ['tamper', 'race', 'webhook', 'idor']) {
                    await this.runScenario(key);
                }
                window.dispatchEvent(new CustomEvent('bpm-toast', { detail: { message: '已完成全部 4 項後端防禦實測演練' } }));
            },
            clearAll() {
                this.outputs = {};
                this.badges = {};
                window.dispatchEvent(new CustomEvent('bpm-toast', { detail: { message: '已清除演練輸出' } }));
            }
        }"
    >
        <div class="page-header">
            <div>
                <h1 class="page-title">系統防護與異常演練中心</h1>
                <p class="page-desc">一鍵實際呼叫後端服務與權限把關層模擬異常與惡意請求（於交易沙盒中執行並自動回滾，不污染展示範例單）</p>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <button type="button" class="btn btn-secondary" @click="clearAll()">清除演練結果</button>
                <button type="button" class="btn btn-primary" @click="runAll()">執行全部 4 項防禦演練</button>
            </div>
        </div>

        <section class="lab-grid" aria-label="四大企業防護互動演練">
            <article class="card">
                <div class="card-header">
                    <div>
                        <span class="badge badge-dark">防護演練 01</span>
                        <h2 class="card-title" style="margin-top: 8px;">防範金額被惡意竄改</h2>
                    </div>
                    <span class="badge badge-green" x-show="badges.tamper" x-cloak x-text="badges.tamper"></span>
                </div>
                <div class="card-body">
                    <p style="margin: 0 0 8px; font-size: 13.5px; color: var(--ink-secondary);">
                        模擬送單時總金額被偷偷改成 NT$ 1，驗證系統強制依品項單價重新加總，不讓高價單繞過財務審核。
                    </p>
                    <div style="font-size: 12px; color: var(--ink-muted); margin-bottom: 14px;">
                        技術機制：PHP <code class="mono">BCMath</code> 後端精確重算
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        style="margin-bottom: 12px;"
                        :disabled="running.tamper === true"
                        @click="runScenario('tamper')"
                        x-text="running.tamper ? '執行中...' : '執行改價攔截演練'"
                    >執行改價攔截演練</button>
                    <pre class="code-box" x-show="outputs.tamper" x-cloak x-text="outputs.tamper"></pre>
                </div>
            </article>

            <article class="card">
                <div class="card-header">
                    <div>
                        <span class="badge badge-dark">防護演練 02</span>
                        <h2 class="card-title" style="margin-top: 8px;">防止連點重複核准</h2>
                    </div>
                    <span class="badge badge-green" x-show="badges.race" x-cloak x-text="badges.race"></span>
                </div>
                <div class="card-body">
                    <p style="margin: 0 0 8px; font-size: 13.5px; color: var(--ink-secondary);">
                        模擬主管因網路卡頓在 1 秒內連續點擊兩次「核准」（或雙開分頁重複提交），確保系統只放行一次、絕不重複寫入紀錄。
                    </p>
                    <div style="font-size: 12px; color: var(--ink-muted); margin-bottom: 14px;">
                        技術機制：資料庫交易行鎖 <code class="mono">lockForUpdate()</code>
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        style="margin-bottom: 12px;"
                        :disabled="running.race === true"
                        @click="runScenario('race')"
                        x-text="running.race ? '執行中...' : '執行連點核准演練'"
                    >執行連點核准演練</button>
                    <pre class="code-box" x-show="outputs.race" x-cloak x-text="outputs.race"></pre>
                </div>
            </article>

            <article class="card">
                <div class="card-header">
                    <div>
                        <span class="badge badge-dark">防護演練 03</span>
                        <h2 class="card-title" style="margin-top: 8px;">防止 ERP 網路不穩重複入帳</h2>
                    </div>
                    <span class="badge badge-green" x-show="badges.webhook" x-cloak x-text="badges.webhook"></span>
                </div>
                <div class="card-body">
                    <p style="margin: 0 0 8px; font-size: 13.5px; color: var(--ink-secondary);">
                        模擬外部 ERP 因連線不穩連續回報 3 次「已立帳」，驗證系統只寫入一次單號，絕不重複立帳。
                    </p>
                    <div style="font-size: 12px; color: var(--ink-muted); margin-bottom: 14px;">
                        技術機制：HMAC-SHA256 簽章驗真 ＋ 冪等防重
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        style="margin-bottom: 12px;"
                        :disabled="running.webhook === true"
                        @click="runScenario('webhook')"
                        x-text="running.webhook ? '執行中...' : '執行重複回報演練'"
                    >執行重複回報演練</button>
                    <pre class="code-box" x-show="outputs.webhook" x-cloak x-text="outputs.webhook"></pre>
                </div>
            </article>

            <article class="card">
                <div class="card-header">
                    <div>
                        <span class="badge badge-dark">防護演練 04</span>
                        <h2 class="card-title" style="margin-top: 8px;">防止跨部門偷看他人單據</h2>
                    </div>
                    <span class="badge badge-green" x-show="badges.idor" x-cloak x-text="badges.idor"></span>
                </div>
                <div class="card-body">
                    <p style="margin: 0 0 8px; font-size: 13.5px; color: var(--ink-secondary);">
                        模擬業務部員工直接修改網址編號企圖讀取研發部採購單，驗證系統立即拒絕存取且不洩漏內容。
                    </p>
                    <div style="font-size: 12px; color: var(--ink-muted); margin-bottom: 14px;">
                        技術機制：RBAC Policy 物件層級權限（<code class="mono">403</code> 攔截）
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        style="margin-bottom: 12px;"
                        :disabled="running.idor === true"
                        @click="runScenario('idor')"
                        x-text="running.idor ? '執行中...' : '執行跨部門存取演練'"
                    >執行跨部門存取演練</button>
                    <pre class="code-box" x-show="outputs.idor" x-cloak x-text="outputs.idor"></pre>
                </div>
            </article>
        </section>

        <section class="banner banner-sod" style="margin-top: 22px;">
            <div>
                <strong>想檢視系統分層架構、7 張核心資料表關聯與上線 12 項品質檢查清單？</strong>
                <div style="font-size: 13px; color: var(--ink-secondary); margin-top: 2px;">
                    完整設計總覽與系統規格文件皆收錄於獨立的「系統架構與規格」分頁。
                </div>
            </div>
            <a href="{{ route('web.architecture.index') }}" class="btn btn-primary">前往系統架構與規格 →</a>
        </section>
    </div>
@endsection
