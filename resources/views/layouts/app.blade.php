<!DOCTYPE html>
<html lang="zh-Hant" data-theme="sage">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="csrf-token" content="{{ csrf_token() }}" />
    <title>@yield('title', '採購簽核中心') — Enterprise Purchase BPM</title>

    {{-- 防止切換非預設主題時畫面閃爍 --}}
    <script>
        (function () {
            try {
                var saved = localStorage.getItem('purchase_bpm_theme');
                var valid = ['paper', 'industrial', 'slatebank', 'sage', 'espresso', 'nord'];
                if (saved && valid.indexOf(saved) !== -1) {
                    document.documentElement.setAttribute('data-theme', saved);
                }
            } catch (_) {}
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;600;700&family=IBM+Plex+Sans:wght@400;500;600;700&family=Noto+Sans+TC:wght@400;500;600;700&display=swap" rel="stylesheet" />

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body x-data="bpmShell(@js(session('toast', '')))" @keydown.escape.window="themeMenuOpen = false; closeDrawer()">
    {{-- 手機版抽屜背景遮罩 --}}
    <div class="sidebar-backdrop" @click="closeDrawer()" aria-hidden="true"></div>

    <div class="app-shell">
        {{-- 左側導覽側邊欄 --}}
        <aside class="sidebar" aria-label="主導覽側邊欄">
            <div class="sidebar-brand">
                <a href="{{ route('web.orders.index') }}" class="brand-left">
                    <div class="brand-mark">BP</div>
                    <div class="brand-text">
                        <strong>Purchase BPM</strong>
                        <span>Laravel 13 Dual-Entry</span>
                    </div>
                </a>
                <button type="button" class="btn-close-drawer" @click="closeDrawer()" aria-label="關閉選單">
                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>

            <div class="sidebar-section">
                <div class="sidebar-label">核心作業</div>
                <nav class="side-nav" aria-label="側邊主選單">
                    <a href="{{ route('web.orders.index') }}" class="side-link {{ ($activeNav ?? '') === 'dashboard' ? 'active' : '' }}">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/></svg>
                        採購簽核列表
                    </a>

                    @php
                        $detailHref = (isset($firstVisibleOrderId) && $firstVisibleOrderId && \Illuminate\Support\Facades\Route::has('web.orders.show'))
                            ? route('web.orders.show', ['purchaseOrder' => $firstVisibleOrderId])
                            : route('web.orders.index');
                    @endphp
                    <a href="{{ $detailHref }}" class="side-link {{ ($activeNav ?? '') === 'detail' ? 'active' : '' }}">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                        單據詳情與簽核
                    </a>

                    @if($canCreateOrder ?? false)
                        <a href="{{ \Illuminate\Support\Facades\Route::has('web.orders.create') ? route('web.orders.create') : '#' }}" class="side-link {{ ($activeNav ?? '') === 'create' ? 'active' : '' }}">
                            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                            新增採購申請單
                        </a>
                    @endif
                </nav>
            </div>

            <div class="sidebar-section">
                <div class="sidebar-label">系統防護與擴充</div>
                <nav class="side-nav" aria-label="防護與架構選單">
                    <a href="{{ \Illuminate\Support\Facades\Route::has('web.security-lab.index') ? route('web.security-lab.index') : '#' }}" class="side-link {{ ($activeNav ?? '') === 'lab' ? 'active' : '' }}">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        系統防護與演練
                    </a>
                    <a href="{{ \Illuminate\Support\Facades\Route::has('web.architecture.index') ? route('web.architecture.index') : '#' }}" class="side-link {{ ($activeNav ?? '') === 'arch' ? 'active' : '' }}">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
                        系統架構與規格
                    </a>
                </nav>
            </div>

            <div class="sidebar-api-box">
                <div style="font-size: 12px; color: var(--sidebar-muted); margin-bottom: 8px; font-weight: 600;">RESTful OpenAPI 3.1</div>
                <a href="{{ url('/docs/api') }}" target="_blank" rel="noopener noreferrer" class="btn-api-side">
                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>
                    API Docs (/docs/api)
                </a>
            </div>

            <div class="sidebar-footer">
                <div class="side-user">
                    <div class="side-avatar">{{ $currentAvatar ?? '林' }}</div>
                    <div class="side-user-meta">
                        <strong>{{ $currentUser->name ?? '林志強' }}</strong>
                        <span>{{ $currentUser->department?->name ?? '業務部' }} · {{ $currentUser->role->label() }}</span>
                    </div>
                </div>
                <button type="button" class="btn-side-reset" @click="openResetDialog()">重置展示範例資料</button>
            </div>
        </aside>

        {{-- 右側主工作區 --}}
        <div class="workspace">
            <header class="topbar">
                <div class="topbar-left">
                    <button type="button" class="btn-menu-mobile" @click="openDrawer()" aria-label="開啟主選單">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                        選單
                    </button>

                    <div class="role-switcher" role="group" aria-label="切換體驗身分">
                        <span class="role-label">切換體驗身分：</span>
                        @foreach(($demoRoles ?? []) as $roleKey => $roleInfo)
                            <form method="POST" action="{{ route('web.demo.switch-role') }}" style="display: inline;">
                                @csrf
                                <input type="hidden" name="role" value="{{ $roleKey }}" />
                                <button
                                    type="submit"
                                    class="role-btn {{ ($currentRoleKey ?? '') === $roleKey ? 'active' : '' }}"
                                    aria-pressed="{{ ($currentRoleKey ?? '') === $roleKey ? 'true' : 'false' }}"
                                >
                                    {{ $roleInfo['label'] }}
                                </button>
                            </form>
                        @endforeach
                    </div>
                </div>

                {{-- 6 主題精簡切換下拉選單 --}}
                <div class="theme-dropdown" @click.outside="themeMenuOpen = false">
                    <button
                        type="button"
                        class="theme-trigger"
                        @click="themeMenuOpen = !themeMenuOpen"
                        aria-haspopup="menu"
                        :aria-expanded="String(themeMenuOpen)"
                        aria-controls="themeMenu"
                        title="切換主題配色"
                    >
                        <span class="theme-swatch" :style="`background: ${currentTheme.color};`"></span>
                        <span x-text="currentTheme.label">抹茶霧灰</span>
                        <svg class="icon theme-chevron" viewBox="0 0 24 24" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                    </button>

                    <div class="theme-menu" id="themeMenu" role="menu" aria-label="選擇主題配色" x-show="themeMenuOpen" x-cloak>
                        <template x-for="theme in themes" :key="theme.id">
                            <button
                                type="button"
                                class="theme-option"
                                :class="{ active: currentThemeId === theme.id }"
                                role="menuitemradio"
                                :aria-checked="String(currentThemeId === theme.id)"
                                @click="selectTheme(theme.id)"
                            >
                                <span class="theme-option-left">
                                    <span class="theme-swatch" :style="`background: ${theme.color};`"></span>
                                    <span x-text="theme.label"></span>
                                </span>
                                <svg x-show="currentThemeId === theme.id" class="icon theme-check" viewBox="0 0 24 24" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                            </button>
                        </template>
                    </div>
                </div>
            </header>

            <main class="main-wrap">
                @yield('content')
            </main>
        </div>
    </div>

    {{-- 重置展示範例資料二次確認彈窗 --}}
    <dialog class="app-dialog" id="resetConfirmDialog" aria-labelledby="resetConfirmDialogTitle" @click="if ($event.target === $el) closeResetDialog()">
        <div class="dialog-header">
            <strong id="resetConfirmDialogTitle" style="font-size: 15px;">確認重置展示範例資料？</strong>
            <button type="button" class="btn btn-sm btn-secondary" @click="closeResetDialog()" aria-label="關閉視窗">✕</button>
        </div>
        <div class="dialog-body">
            <p style="margin: 0; color: var(--ink-secondary); font-size: 13.5px;">
                這將清除你目前新增與簽核過的測試單據，並還原成預設 8 筆範例採購單與核決權限規則（目前選擇的主題配色會保留）。
            </p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" @click="closeResetDialog()">取消</button>
            <form
                method="POST"
                action="{{ route('web.demo.reset') }}"
                style="display: inline;"
                x-data="{ submitting: false }"
                @submit="if (submitting) { $event.preventDefault(); return; } submitting = true"
            >
                @csrf
                <button type="submit" class="btn btn-primary" :disabled="submitting" x-text="submitting ? '重置中...' : '確認重置'">確認重置</button>
            </form>
        </div>
    </dialog>

    {{-- 全域操作回饋 Toast --}}
    <div class="toast" x-show="toastVisible" x-cloak role="status" aria-live="polite" x-text="toastMessage"></div>

    @stack('scripts')
</body>
</html>
