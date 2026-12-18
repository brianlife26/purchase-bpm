import Alpine from 'alpinejs';

/**
 * 全站 6 套精修主題清單（預設抹茶霧灰 sage，儲存於 localStorage）
 */
const THEMES = [
    { id: 'paper', label: '紙感暖白', color: '#2B3034' },
    { id: 'industrial', label: '德國工業灰', color: '#495057' },
    { id: 'slatebank', label: '銀行深石板', color: '#2B4C6F' },
    { id: 'sage', label: '抹茶霧灰', color: '#3A5749' },
    { id: 'espresso', label: '煙燻暖褐', color: '#57463B' },
    { id: 'nord', label: '深夜霧藍', color: '#5D87B5' },
];

const THEME_STORAGE_KEY = 'purchase_bpm_theme';

/**
 * 全站殼層 Alpine 元件：管理手機抽屜選單、主題切換與全域 Toast 提示。
 */
Alpine.data('bpmShell', (initialToast = '') => ({
    drawerOpen: false,
    themeMenuOpen: false,
    themes: THEMES,
    currentThemeId: 'sage',
    toastMessage: initialToast || '',
    toastVisible: Boolean(initialToast),
    toastTimer: null,

    init() {
        try {
            const saved = localStorage.getItem(THEME_STORAGE_KEY);
            if (saved && this.themes.some((t) => t.id === saved)) {
                this.currentThemeId = saved;
            }
        } catch (_) {
            this.currentThemeId = 'sage';
        }

        document.documentElement.setAttribute('data-theme', this.currentThemeId);

        if (this.toastVisible) {
            this.scheduleHideToast();
        }

        window.addEventListener('bpm-toast', (event) => {
            if (event.detail && event.detail.message) {
                this.showToast(event.detail.message);
            }
        });
    },

    get currentTheme() {
        return this.themes.find((t) => t.id === this.currentThemeId) || this.themes[3];
    },

    openDrawer() {
        this.drawerOpen = true;
        document.body.classList.add('drawer-open');
    },

    closeDrawer() {
        this.drawerOpen = false;
        document.body.classList.remove('drawer-open');
    },

    selectTheme(themeId) {
        const picked = this.themes.find((t) => t.id === themeId);
        if (!picked) {
            return;
        }
        this.currentThemeId = picked.id;
        document.documentElement.setAttribute('data-theme', picked.id);
        try {
            localStorage.setItem(THEME_STORAGE_KEY, picked.id);
        } catch (_) {}
        this.themeMenuOpen = false;
        this.showToast(`已切換主題：${picked.label}`);
    },

    openResetDialog() {
        this.closeDrawer();
        const dialog = document.getElementById('resetConfirmDialog');
        if (dialog && typeof dialog.showModal === 'function') {
            dialog.showModal();
        }
    },

    closeResetDialog() {
        const dialog = document.getElementById('resetConfirmDialog');
        if (dialog && dialog.open) {
            dialog.close();
        }
    },

    showToast(message) {
        this.toastMessage = message;
        this.toastVisible = true;
        this.scheduleHideToast();
    },

    scheduleHideToast() {
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => {
            this.toastVisible = false;
        }, 3000);
    },
}));

window.Alpine = Alpine;
Alpine.start();
