# 企業採購多層簽核與 ERP 對帳中心（Purchase BPM）

單一專案雙入口的企業採購簽核與 ERP 對帳系統：以 **Laravel 13 ＋ PHP 8.4 ＋ MySQL 8** 打造，網頁後台（Blade ＋ Tailwind CSS v4 ＋ Alpine.js）與對外 RESTful API（`/api/v1/*` ＋ OpenAPI 3.1 互動文件）共用同一層商業邏輯服務（Services）與權限把關（Policies）。

![企業採購多層簽核與 ERP 對帳中心操作展示](docs/assets/demo.gif)

---

## 核心工程特性

- **雙入口高內聚架構**：網頁後台與 `/api/v1` 統一呼叫 `PurchaseOrderService`、`PurchaseApprovalService`、`ErpSyncService` 與 `PurchaseOrderPolicy`，零重複商業邏輯，免跨網域（CORS）維運負擔。
- **帳務定點數與改價防護**：資料庫採用 `DECIMAL(12,2)`，後端無視任何前端傳入的總額／小計，一律以 PHP `BCMath` 由品項數量與單價重算，並於驗證層拒絕負數與科學記號輸入。
- **核決權限表與職責分離（SoD）**：
  - 未滿 `NT$ 50,000` 由部門主管核准結案；達 `NT$ 50,000` 自動加簽財務主管複審（門檻存於 `approval_rules` 表，送審時鎖定 `approval_route`）。
  - 申請人嚴禁自審；部門主管自提採購單時依層級自動向上跳關，直送財務主管複審；財務主管不開放建單。
- **高併發防連點與不可竄改稽核**：簽核核准、退回與重送皆包於 `DB::transaction` ＋ InnoDB `lockForUpdate()` 悲觀行鎖，重複連點安全回傳 `409 Conflict`；所有異動寫入 `approval_logs`（Model 層攔截 `updating`/`deleting`）。
- **跨部門資料隔離（RBAC ＋ IDOR 防護）**：員工僅見本人單據、部門主管僅見本部門單據、財務主管見簽核路線含財務或 ERP 拋轉失敗單，非本人不可見他人草稿，越權統一回傳 `403 Forbidden`。
- **ERP 交易後解耦拋轉與冪等回呼**：簽核狀態與 `erp_sync_status` 分離；核准結案後透過 `DB::afterCommit` 觸發模擬拋轉，回呼端點以 `HMAC-SHA256`（`hash_equals` 常數時間比對）驗簽，並以 `webhook_events.event_id` 唯一索引防止重複入帳；拋轉失敗時由財務主管手動觸發補送。

---

## 十萬筆資料 MySQL 8 `EXPLAIN` 實測對比

列表查詢採用複合索引 `idx_dept_status_created (department_id, status, created_at)` 搭配游標分頁（Cursor Pagination）。以下為本機 Docker MySQL 8.0 寫入 `100,008` 筆資料（業務部已核准 `55,003` 筆）定位第 50,000 筆深層分頁之實測結果（腳本：[scripts/benchmark_explain.php](scripts/benchmark_explain.php)）：

| 查詢方式 | `type` | 命中索引（`key`） | `Extra` | `EXPLAIN ANALYZE` | PHP 5 次查詢中位數 |
|---|---|---|---|---|---|
| 優化前（無複合索引 ＋ `OFFSET 50000`） | `ALL` | `NULL` | `Using where; Using filesort` | `147 ms` | `106.19 ms` |
| 優化後（複合索引 ＋ 游標分頁） | `range` | `idx_dept_status_created` | `Using index condition; Backward index scan` | `0.51 ms` | `2.56 ms`（快約 41 倍） |

---

## 對外 RESTful API 一覽（OpenAPI 3.1）

啟動服務後可直接開啟 `/docs/api` 檢視由 `dedoc/scramble` 自動產生的互動式規格文件。

| 方法 | 路徑 | 認證／權限 | 說明 |
|---|---|---|---|
| `GET` | `/api/v1/purchase-orders` | `auth:sanctum` ＋ Policy | 依角色權限過濾之游標分頁清單（支援 `status`、`search`、`cursor`） |
| `POST` | `/api/v1/purchase-orders` | `auth:sanctum` ＋ Policy | 建立並送審採購單（BCMath 重算、財務呼叫回傳 403） |
| `GET` | `/api/v1/purchase-orders/{id}` | `auth:sanctum` ＋ Policy | 取得單據詳情與簽核紀錄（跨部門越權回傳 403） |
| `PUT` | `/api/v1/purchase-orders/{id}/resubmit` | `auth:sanctum` ＋ Policy | 申請人修改退回單據並填寫修改說明重送（版次加一） |
| `POST` | `/api/v1/purchase-orders/{id}/approve` | `auth:sanctum` ＋ Policy | 核准目前關卡（行鎖防連點 409、自審攔截 403） |
| `POST` | `/api/v1/purchase-orders/{id}/reject` | `auth:sanctum` ＋ Policy | 退回申請人修改（退回原因必填 422） |
| `POST` | `/api/v1/purchase-orders/{id}/erp-retry` | `auth:sanctum` ＋ 財務 | 手動重新拋轉失敗之 ERP 單據（非失敗狀態回傳 409） |
| `POST` | `/api/v1/webhooks/erp-sync` | `X-Webhook-Signature` ＋ 節流 | 外部 ERP 單號回寫（HMAC-SHA256 驗簽 401、`event_id` 冪等防重） |

---

## 系統技術棧與資料模型

- **後端**：PHP 8.4（`bcmath`、`pdo_mysql`、`session.upload_progress.enabled = 0`）、Laravel 13、Laravel Sanctum、`dedoc/scramble`
- **前端**：Laravel Blade、Tailwind CSS v4、Alpine.js（抹茶霧灰雙欄設計系統，內建 6 套 WCAG 2.1 AA 主題與手機抽屜選單）
- **資料庫**：MySQL 8.0（InnoDB，語法相容 MariaDB）—— 7 張核心表：`departments`、`users`、`purchase_orders`、`purchase_order_items`、`approval_rules`、`approval_logs`、`webhook_events`
- **品質與 CI**：PHPUnit（44 項測試、324 assertions）、GitHub Actions（`.github/workflows/ci.yml`，自動執行 `composer audit`、Vite 建置與全套測試）

---

## 本機開發啟動（Docker Compose）

```bash
# 1. 複製環境設定檔
cp .env.example .env

# 2. 啟動 Nginx + PHP 8.4-FPM + MySQL 8 容器
docker compose up -d --build

# 3. 安裝後端相依、產生金鑰並寫入八筆展示劇本資料
docker compose exec -T app composer install
docker compose exec -T app php artisan key:generate
docker compose exec -T app php artisan migrate:fresh --seed

# 4. 本機建置前端靜態資源
npm ci
npm run build
```

啟動後可存取：
- 企業採購簽核後台：`http://localhost/`
- 系統防護與異常演練中心：`http://localhost/security-lab`
- 系統架構與 12 項品質檢查清單：`http://localhost/architecture`
- OpenAPI 3.1 互動規格文件：`http://localhost/docs/api`
- 健康檢查端點：`http://localhost/up`

### 執行測試與安全稽核

```bash
docker compose exec -T app php artisan test
docker compose exec -T app composer audit
```

### 重現十萬筆壓測（僅限本機）

```bash
docker compose exec -T app php artisan db:seed --class=BenchmarkSeeder
docker compose exec -T app php scripts/benchmark_explain.php
docker compose exec -T app php artisan demo:reset
```

---

## Linux cPanel 共用主機部署指引

1. **本機預先建置靜態資源與正式相依**：
   - 執行 `npm ci && npm run build` 產生 `public/build/`。
   - 打包上傳時**排除 `node_modules/`、`.git/`、`tests/`**，並於伺服器或打包環境執行 `composer install --no-dev --optimize-autoloader`，確保符合共用主機檔案數上限。
2. **主機環境與目錄設定**：
   - cPanel PHP Selector 選擇 **PHP 8.4**，確認啟用 `bcmath`、`pdo_mysql` 並關閉 `session.upload_progress.enabled = 0`。
   - 網站根目錄指向 `public/`（Cloudflare 採 Full strict ＋ Always Use HTTPS，`public/.htaccess` 已確認無重複 HTTPS 轉址）。
   - 於主機建立正式 `.env`，設定 `APP_ENV=production`、`APP_DEBUG=false`、正式資料庫帳密與高強度 `ERP_WEBHOOK_SECRET`。
3. **初始化與快取最佳化**：
   ```bash
   php artisan migrate --force
   php artisan db:seed --class=DemoDataSeeder --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
4. **每日自動還原展示資料（cPanel Cron Job）**：
   於 cPanel Cron Jobs 新增每日凌晨 04:00 排程：
   ```cron
   0 4 * * * /usr/local/bin/php /home/<cpanel_user>/<app_dir>/artisan demo:reset >> /dev/null 2>&1
   ```
5. **上線後健康檢查**：確認 `/up` 回傳 HTTP 200、`/docs/api` 正常載入，並於網頁後台走完一次建單、簽核與四項防護演練。

---

## 相關規格文件

- 系統設計規格：[docs/SDD.md](docs/SDD.md)
- 里程碑開發計畫：[docs/PLAN.md](docs/PLAN.md)
