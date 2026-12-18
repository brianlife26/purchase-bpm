@extends('layouts.app')

@section('title', $editOrder ? "修改採購申請單 {$editOrder->order_no}" : '新增採購申請單')

@section('content')
    @php
        $isEditMode = $editOrder !== null;
        $defaultTitle = old('title', $editOrder?->title ?? '');
        $defaultAttachments = old('attachments_count', $editOrder?->attachments_count ?? 1);
        $defaultNote = old('note', '');
        $formAction = $isEditMode
            ? route('web.orders.resubmit', $editOrder)
            : route('web.orders.store');

        $roleLabelMap = [
            'employee' => '一般員工',
            'manager' => '部門主管',
            'finance' => '財務主管',
            'admin' => '系統管理員',
        ];
    @endphp

    <div
        x-data="{
            title: @js($defaultTitle),
            attachments: @js($defaultAttachments),
            items: @js($initialItems),
            addRow() {
                this.items.push({ name: '', quantity: 1, unit_price: '' });
            },
            removeRow(index) {
                if (this.items.length > 1) {
                    this.items.splice(index, 1);
                }
            },
            fillSample() {
                this.title = '產線工業電腦與條碼掃描器採購';
                this.attachments = 3;
                this.items = [
                    { name: '無風扇工業電腦 IPC-500', quantity: 2, unit_price: 26000 },
                    { name: '無線二維條碼掃描槍', quantity: 4, unit_price: 4000 },
                ];
                window.dispatchEvent(new CustomEvent('bpm-toast', { detail: { message: '已帶入測試品項（預覽 NT$ 68,000）' } }));
            },
            rowSubtotal(item) {
                const qty = Number(item.quantity) || 0;
                const price = Number(item.unit_price) || 0;
                return qty * price;
            },
            get previewTotal() {
                return this.items.reduce((sum, it) => sum + this.rowSubtotal(it), 0);
            },
            formatTwd(amount) {
                return 'NT$ ' + Number(amount || 0).toLocaleString('zh-TW');
            }
        }"
    >
        @if(! $blocked && ! $isEditMode)
            <div class="hint-strip">
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>
                <span>點右上角「帶入範例品項」即可免打字體驗建單與簽核流轉。</span>
            </div>
        @endif

        <div class="page-header">
            <div>
                <h1 class="page-title">
                    {{ $isEditMode ? "修改並重新送審 {$editOrder->order_no}" : '新增採購申請單' }}
                </h1>
                <p class="page-desc">
                    填寫品項與數量，總金額自動計算；送出後系統會再算一次，前端改不了（<code class="mono">BCMath</code>）。
                </p>
            </div>
            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                @if(! $blocked && ! $isEditMode)
                    <button type="button" class="btn btn-primary" @click="fillSample()">帶入範例品項（NT$ 68,000）</button>
                @endif
                <a href="{{ route('web.orders.index') }}" class="btn btn-secondary">返回列表</a>
            </div>
        </div>

        {{-- 權限攔截橫幅（財務不開放建單／非申請人不可修改退回單） --}}
        @if($blocked)
            <section class="banner banner-danger">
                <div>
                    <div class="banner-title">{{ $blocked['title'] }}</div>
                    <div class="banner-sub">{{ $blocked['sub'] }}</div>
                </div>
                <a href="{{ route('web.orders.index') }}" class="btn btn-primary">返回列表</a>
            </section>
        @else
            {{-- 退回修改模式：顯示最後一筆退回原因 --}}
            @if($isEditMode && $lastRejectLog)
                @php
                    $rejectActor = $lastRejectLog->actor
                        ? $lastRejectLog->actor->name.'（'.($roleLabelMap[$lastRejectLog->actor_role] ?? $lastRejectLog->actor_role).'）'
                        : '簽核人';
                @endphp
                <section class="banner banner-danger">
                    <div>
                        <div class="banner-title">退回原因</div>
                        <div class="banner-sub">{{ $rejectActor }}：{{ $lastRejectLog->comment }}</div>
                    </div>
                </section>
            @endif

            {{-- 部門主管自提提醒（SoD 自動跳關） --}}
            @if($currentUser->isManager())
                <section class="banner banner-action">
                    <div>
                        <div class="banner-title">動態簽核路由提醒（主管自提規則）</div>
                        <div class="banner-sub">
                            你是部門主管，不能核准自己的單，所以送出後會<strong>直接交給財務主管複審</strong>（SoD）。
                        </div>
                    </div>
                </section>
            @endif

            <form
                class="card"
                method="POST"
                action="{{ $formAction }}"
                novalidate
                x-data="{ submitting: false }"
                @submit="if (submitting) { $event.preventDefault(); return; } submitting = true"
            >
                @csrf
                @if($isEditMode)
                    @method('PUT')
                @endif

                <div class="card-header">
                    <h2 class="card-title">基本申請資訊</h2>
                    <span
                        class="badge"
                        :class="previewTotal >= 50000 ? 'badge-blue' : ''"
                        x-text="previewTotal >= 50000 ? '已達 NT$ 50,000：將自動加簽財務主管' : '未滿 NT$ 50,000：部門主管核准即結案'"
                    >
                        未滿 NT$ 50,000：部門主管核准即結案
                    </span>
                </div>

                <div class="card-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="orderTitle">採購事由（必填）</label>
                            <input
                                id="orderTitle"
                                name="title"
                                type="text"
                                class="input @error('title') is-error @enderror"
                                x-model="title"
                                required
                                placeholder="例如：研發部伺服器 SSD 擴充與備援電源採購"
                            />
                            @error('title')
                                <div class="field-error">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="field">
                            <label for="attachmentsCount">檢附廠商報價單數量（滿 5 萬建議附 3 份）</label>
                            <input
                                id="attachmentsCount"
                                name="attachments_count"
                                type="number"
                                min="0"
                                max="20"
                                class="input num @error('attachments_count') is-error @enderror"
                                x-model="attachments"
                            />
                            @error('attachments_count')
                                <div class="field-error">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    {{-- Alpine.js 動態增減明細表 --}}
                    <div style="margin-top: 24px;">
                        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                            <strong style="font-size: 14.5px;">採購品項明細（無刷新增減列）</strong>
                            <button type="button" class="btn btn-sm btn-secondary" @click="addRow()">＋ 新增一列明細</button>
                        </div>

                        <div class="table-wrap" style="border: 1px solid var(--border); border-radius: var(--radius-sm);">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th style="width: 46%; min-width: 200px;">品項名稱與規格</th>
                                        <th style="width: 14%; min-width: 90px;">數量</th>
                                        <th style="width: 18%; min-width: 120px;">單價（NT$）</th>
                                        <th style="width: 14%; text-align: right;">預覽小計</th>
                                        <th style="width: 8%; text-align: center;">刪除</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(item, idx) in items" :key="idx">
                                        <tr>
                                            <td>
                                                <input
                                                    type="text"
                                                    class="input"
                                                    :name="`items[${idx}][name]`"
                                                    :aria-label="`第 ${idx + 1} 列品項名稱`"
                                                    x-model="item.name"
                                                    placeholder="輸入品名規格"
                                                    required
                                                />
                                            </td>
                                            <td>
                                                <input
                                                    type="number"
                                                    min="1"
                                                    class="input num"
                                                    :name="`items[${idx}][quantity]`"
                                                    :aria-label="`第 ${idx + 1} 列數量`"
                                                    x-model="item.quantity"
                                                    required
                                                />
                                            </td>
                                            <td>
                                                <input
                                                    type="number"
                                                    min="0"
                                                    step="0.01"
                                                    class="input num"
                                                    :name="`items[${idx}][unit_price]`"
                                                    :aria-label="`第 ${idx + 1} 列單價`"
                                                    x-model="item.unit_price"
                                                    placeholder="請輸入單價"
                                                    required
                                                />
                                            </td>
                                            <td style="text-align: right; font-weight: 700;" class="num" x-text="formatTwd(rowSubtotal(item))"></td>
                                            <td style="text-align: center;">
                                                <button
                                                    type="button"
                                                    class="btn btn-sm btn-danger-outline"
                                                    :aria-label="`刪除第 ${idx + 1} 列`"
                                                    :disabled="items.length <= 1"
                                                    @click="removeRow(idx)"
                                                >✕</button>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        @if($errors->has('items') || $errors->has('items.*'))
                            <div class="field-error" style="margin-top: 8px;">
                                {{ $errors->first('items') ?: $errors->first('items.*') }}
                            </div>
                        @endif
                    </div>

                    {{-- 退回修改模式：修改說明必填 --}}
                    @if($isEditMode)
                        <div class="field" style="margin-top: 20px;">
                            <label for="resubmitNote">修改說明（必填，會記在簽核紀錄）</label>
                            <textarea
                                id="resubmitNote"
                                name="note"
                                class="textarea @error('note') is-error @enderror"
                                rows="3"
                                required
                                placeholder="例如：已補附第 3 家廠商報價單。"
                            >{{ $defaultNote }}</textarea>
                            @error('note')
                                <div class="field-error">{{ $message }}</div>
                            @enderror
                        </div>
                    @endif

                    <div style="margin-top: 20px; padding: 16px 18px; background: var(--surface-subtle); border: 1px solid var(--border); border-radius: var(--radius-md); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
                        <div>
                            <div style="font-size: 12.5px; color: var(--ink-muted);">
                                這裡的金額只是預覽；送出後系統會依單價 × 數量重新計算（<code class="mono">BCMath</code>）。
                            </div>
                            <div style="margin-top: 4px; font-size: 19px; font-weight: 700;">
                                預覽總計：<span class="num" style="color: var(--primary);" x-text="formatTwd(previewTotal)">NT$ 0</span>
                            </div>
                        </div>
                        <div style="display: flex; gap: 8px;">
                            <a href="{{ route('web.orders.index') }}" class="btn btn-secondary">取消</a>
                            <button type="submit" class="btn btn-primary" :disabled="submitting">
                                <span x-text="submitting ? '送出處理中...' : '{{ $isEditMode ? '重新送審 →' : '送出採購申請 →' }}'">
                                    {{ $isEditMode ? '重新送審 →' : '送出採購申請 →' }}
                                </span>
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        @endif
    </div>
@endsection
