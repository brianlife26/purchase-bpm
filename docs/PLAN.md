# 企業採購多層簽核與 ERP 對帳中心：開發計畫（PLAN）

規則：一個 session 只做一個里程碑；停工只能停在檢查點（任務完成、測試通過、無半改檔）。
session 用量接近 70% 且停在檢查點時寫交接清單，開新視窗接續。

| 里程碑 | 標題 | 依賴 | 任務數 |
|---|---|---|---|
| MS1 | 開發環境與專案骨架（Docker Compose ＋ Laravel 13） | 無 | 4 |
| MS2 | 七張核心資料表、簽核引擎與負向自動化測試 | MS1 | 6 |
| MS3 | 對外 RESTful API 與 OpenAPI 3.1 互動文件 | MS2 | 4 |
| MS4 | 企業後台五頁網頁介面與系統防護演練頁 | MS3 | 5 |
| MS5 | 十萬筆效能實測、CI 綠燈、十二項閘門與部署準備 | MS4 | 5 |

## MS1｜開發環境與專案骨架（Docker Compose ＋ Laravel 13）

目標：盤點既有檔案並完成 Git 初始化、Docker Compose 三容器啟動與 Laravel 13 基礎骨架驗證，建立第一條功能分支並完成施工日誌。

依賴：無。涵蓋功能：F1 採購單建立與列表檢視（CRUD 與游標分頁）。

可修改範圍（files_in_scope）：

- `.gitignore`
- `compose.yaml`
- `docker/`
- `composer.json`
- `composer.lock`
- `bootstrap/`
- `config/`
- `public/.htaccess`
- `docs/build-log/`

任務（每個任務完成＝一個檢查點）：

- [ ] MS1-T1：盤點目錄內既有檔案與資料夾並確認排除清單，建立 .gitignore、初始化本機 Git 與開立功能分支 feat/ms1-env-skeleton
- [ ] MS1-T2：建立 Docker Compose（Nginx ＋ PHP 8.4-FPM 含 bcmath 與 pdo_mysql 且關閉 session.upload_progress.enabled = 0 ＋ MySQL 8）
- [ ] MS1-T3：於容器內初始化 Laravel 13 專案，設定 TrustProxies 信任代理標頭並確認 public/.htaccess 無重複 HTTPS 轉址
- [ ] MS1-T4：經開發者同意後安裝 Laravel Sanctum 與 dedoc/scramble，驗證健康檢查 /up 與 /docs/api 基礎路由，並撰寫四格施工日誌 01

| 驗收 | 標準 | 驗證方式 |
|---|---|---|
| MS1-A1 | Docker Compose 三容器皆正常運作，PHP 8.4 安全設定生效 | `docker compose ps && docker compose exec -T app php -v && docker compose exec -T app php -i | findstr session.upload_progress.enabled` |
| MS1-A2 | 健康檢查端點 /up 回傳 200 OK，且已合併回 main 分支 | 手動：啟動容器後以瀏覽器或 curl 存取 http://localhost/up 確認回傳 HTTP 200 |

## MS2｜七張核心資料表、簽核引擎與負向自動化測試

目標：完成七張資料表（含中文欄位註解與複合索引）、八筆範例劇本、核心簽核服務、權限把關、ERP 冪等服務與全數 PHPUnit 測試綠燈。

依賴：MS1。涵蓋功能：F1 採購單建立與列表檢視（CRUD 與游標分頁）、F2 金額由後端精確重算（BCMath 定點數防護）、F3 依金額與規則表動態決定簽核路線（核決權限表）、F4 禁止自審與主管自提自動跳關（職責分離 SoD）、F5 核准退回流程與防連點保護（狀態機與交易行鎖）、F6 退回修改重送與不可竄改軌跡（Audit Log 閉環）、F7 跨部門資料隔離與權限控管（RBAC 與 IDOR 防護）、F8 核准後拋轉入 ERP 系統與失敗補救（HMAC 驗簽與冪等回呼）、F11 每日自動還原展示資料（定時重置排程）。

可修改範圍（files_in_scope）：

- `database/`
- `app/Models/`
- `app/Enums/`
- `app/Services/`
- `app/Policies/`
- `app/Console/Commands/`
- `tests/Unit/`
- `tests/Feature/PurchaseApprovalTest.php`
- `docs/build-log/`

任務（每個任務完成＝一個檢查點）：

- [ ] MS2-T1：切出功能分支 feat/ms2-core-engine，撰寫七張資料表 Migration（`DECIMAL(12,2)`、複合索引 `idx_dept_status_created`、欄位中文註解）與 Eloquent Models／Enums
- [ ] MS2-T2：建立八筆劇本 Seeder（含研發部跨部門單 #7 與 ERP 拋轉失敗單 #8）、approval_rules 預設規則與每日還原指令 demo:reset
- [ ] MS2-T3：實作 PurchaseOrderService 與 PurchaseApprovalService（PHP BCMath 重算、送審鎖定簽核路線、SoD 向上跳關、DB::transaction ＋ lockForUpdate 核准與退回、退回修改重送記前後差異）
- [ ] MS2-T4：實作 PurchaseOrderPolicy（跨部門隔離 403、財務可見路線含財務或拋轉失敗單、排除他人草稿、財務不開放建單）
- [ ] MS2-T5：實作 ErpSyncService（DB::afterCommit 模擬拋轉、HMAC-SHA256 驗簽、webhook_events 冪等防重、財務手動重送 erp-retry）
- [ ] MS2-T6：撰寫 PHPUnit 核心與負向測試（改價重算、連點競態 409、跨部門越權 403、主管自提小額單財務簽後仍可見、重複 Webhook 防重），全數通過並寫施工日誌 02

| 驗收 | 標準 | 驗證方式 |
|---|---|---|
| MS2-A1 | 資料庫重建與八筆範例資料寫入成功 | `docker compose exec -T app php artisan migrate:fresh --seed` |
| MS2-A2 | 核心商業邏輯與負向資安測試全數通過 | `docker compose exec -T app php artisan test` |

## MS3｜對外 RESTful API 與 OpenAPI 3.1 互動文件

目標：完成八支 /api/v1 端點、表單驗證、游標分頁與 Scramble /docs/api 互動文件，並通過完整 API 整合測試。

依賴：MS2。涵蓋功能：F9 網頁與對外介面雙入口（RESTful API 與 OpenAPI 3.1 文件）。

可修改範圍（files_in_scope）：

- `app/Http/Controllers/Api/`
- `app/Http/Requests/`
- `app/Http/Resources/`
- `routes/api.php`
- `config/scramble.php`
- `tests/Feature/Api/`
- `docs/build-log/`

任務（每個任務完成＝一個檢查點）：

- [ ] MS3-T1：切出功能分支 feat/ms3-api-docs，建立 API FormRequests（嚴格忽略前端總額欄位）與 JSON API Resources
- [ ] MS3-T2：實作 PurchaseOrderApiController（游標分頁列表、建單、詳情、核准、退回、退回重送、erp-retry）並掛載 Laravel Sanctum 與 PurchaseOrderPolicy
- [ ] MS3-T3：實作 ErpWebhookController（HMAC 驗簽與冪等防重）並設定 dedoc/scramble 產出 /docs/api
- [ ] MS3-T4：撰寫 API 整合測試驗證 200／201／401／403／409／422 與 Webhook 連打三次防重，全數通過並寫施工日誌 03

| 驗收 | 標準 | 驗證方式 |
|---|---|---|
| MS3-A1 | 所有 API Feature Test 通過 | `docker compose exec -T app php artisan test --testsuite=Feature` |
| MS3-A2 | OpenAPI 3.1 互動文件可正常開啟並列出八支端點 | 手動：開啟 http://localhost/docs/api 確認畫面正常載入且包含 /api/v1/purchase-orders 與 /api/v1/webhooks/erp-sync |

## MS4｜企業後台五頁網頁介面與系統防護演練頁

目標：依 ui-prototype-revised 抹茶霧灰雙欄設計藍本完成五頁 Blade 介面，與後端服務及權限實接並通過網頁測試。

依賴：MS3。涵蓋功能：F10 互動展示環境與系統防護演練（角色切換、劇本單與架構頁）、F12 列表即時查詢效能條與十萬筆對比（SQL 監測與 EXPLAIN 實測）。

可修改範圍（files_in_scope）：

- `app/Http/Controllers/Web/`
- `resources/views/`
- `resources/css/`
- `resources/js/`
- `routes/web.php`
- `tests/Feature/Web/`
- `docs/build-log/`

任務（每個任務完成＝一個檢查點）：

- [ ] MS4-T1：切出功能分支 feat/ms4-web-ui，建立抹茶霧灰雙欄 Layout（Blade ＋ Tailwind CSS v4 ＋ Alpine.js）、頁頂三角色切換（切換回列表並依權限過濾）與重置範例資料功能
- [ ] MS4-T2：實作採購列表頁（KPI、搜尋、快篩、財務全站隱藏建單入口含空狀態與側欄）與底部即時 SQL 效能條暨 EXPLAIN 展開卡
- [ ] MS4-T3：實作單據詳情與簽核頁（四階段進度軸、核准與退回彈窗、SoD 一鍵切換身分、拋轉失敗財務重送按鈕、右側簽核紀錄時間軸）
- [ ] MS4-T4：實作新增與退回修改頁（`?edit=ID` 編輯模式、一鍵帶入測試品項、Alpine.js 動態增減明細列、修改說明必填）
- [ ] MS4-T5：實作系統防護演練頁（四顆按鈕實打後端驗證改價、連點、重複 Webhook、跨部門 403）與系統架構暨十二項品質清單頁，撰寫 Web 測試全綠並寫施工日誌 04

| 驗收 | 標準 | 驗證方式 |
|---|---|---|
| MS4-A1 | 全站單元與功能測試皆綠燈 | `docker compose exec -T app php artisan test` |
| MS4-A2 | 五頁介面與四項防禦演練手動走完無錯誤且符合手機版 RWD | 手動：開啟 http://localhost 依序驗證三角色切換、建單、簽核流轉、退回修改重送、#8 財務重送 ERP 與四顆防禦演練按鈕 |

## MS5｜十萬筆效能實測、CI 綠燈、十二項閘門與部署準備

目標：完成本機十萬筆查詢計畫實測後還原八筆範例單、建立 GitHub Actions CI、錄製無聲展示動圖、通過上線十二項硬閘門並備妥 cPanel 部署包。

依賴：MS4。涵蓋功能：F12 列表即時查詢效能條與十萬筆對比（SQL 監測與 EXPLAIN 實測）。

可修改範圍（files_in_scope）：

- `database/seeders/BenchmarkSeeder.php`
- `.github/workflows/`
- `scripts/`
- `README.md`
- `resources/views/`
- `docs/build-log/`

任務（每個任務完成＝一個檢查點）：

- [ ] MS5-T1：切出功能分支 feat/ms5-perf-deploy，撰寫十萬筆壓測 Seeder 並於本機 Docker MySQL 實跑 EXPLAIN 優化前後對比，回填真實實測數據後立刻還原回八筆範例單
- [ ] MS5-T2：建立 GitHub Actions CI 工作流（自動執行 PHPUnit 與 composer audit），將真實測試通過支數回填至架構頁檢查清單第五項
- [ ] MS5-T3：執行資安邏輯、規格文件、介面無障礙三項唯讀審查，並逐條實跑上線品質與資安十二項硬閘門取得 PASS 證據
- [ ] MS5-T4：以本機 Python Playwright 自動錄製無聲操作展示動圖並撰寫純工程語言 README.md（替換架構頁真實 GitHub 連結）
- [ ] MS5-T5：於本機執行前端建置與 cPanel 部署檢查（確認無 node_modules/、Composer 加 --no-dev、提供 cPanel Cron 每日 demo:reset 設定步驟），並寫施工日誌 05

| 驗收 | 標準 | 驗證方式 |
|---|---|---|
| MS5-A1 | 全數自動化測試與套件安全稽核通過 | `docker compose exec -T app php artisan test && docker compose exec -T app composer audit` |
| MS5-A2 | 上線十二項硬閘門皆附實跑證據通過且 README 展示動圖已產出 | 手動：核對十二項上線檢查報告全數為 PASS，並開啟 README 展示動圖確認畫面清晰且檔案大小合規 |
