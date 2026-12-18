<#
.SYNOPSIS
    遠振 Linux cPanel 共用主機部署前自動檢查腳本。
.DESCRIPTION
    檢查項目：
    1. public/build/manifest.json 是否已於本機完成 Vite 編譯
    2. public/.htaccess 是否包含重複 HTTPS 轉址規則（避免 Cloudflare Full strict 轉址迴圈）
    3. 排除 node_modules/、.git/、tests/ 後之檔案總數是否遠低於共用主機 100,000 檔案上限
    4. composer.lock 是否存在以供正式環境執行 composer install --no-dev --optimize-autoloader
#>

$ErrorActionPreference = "Stop"
$root = (Resolve-Path "$PSScriptRoot\..").Path

Write-Host "=== cPanel 部署前檢查（$root） ===" -ForegroundColor Cyan

# 1. 檢查前端建置產物
$manifest = Join-Path $root "public\build\manifest.json"
if (-not (Test-Path $manifest)) {
    Write-Error "缺少 public/build/manifest.json，請先執行 npm ci && npm run build"
}
$buildFiles = (Get-ChildItem -Path (Join-Path $root "public\build") -Recurse -File).Count
Write-Host "[PASS] 前端靜態資源已建置（public/build 共 $buildFiles 個檔案）" -ForegroundColor Green

# 2. 檢查 public/.htaccess 無重複 HTTPS 轉址
$htaccess = Get-Content (Join-Path $root "public\.htaccess") -Raw
if ($htaccess -match "HTTPS\s+off|https://") {
    Write-Error "偵測到 public/.htaccess 含有 HTTPS 轉址規則，在 Cloudflare Full strict 下會造成轉址迴圈"
}
Write-Host "[PASS] public/.htaccess 無重複 HTTPS 轉址規則" -ForegroundColor Green

# 3. 檢查 composer.lock
if (-not (Test-Path (Join-Path $root "composer.lock"))) {
    Write-Error "缺少 composer.lock"
}
Write-Host "[PASS] composer.lock 存在（正式環境請執行 composer install --no-dev --optimize-autoloader）" -ForegroundColor Green

# 4. 計算排除 node_modules / .git / tests / docs私有檔 後之檔案總數
$excludeDirs = @("node_modules", ".git", "tests", "ui-prototype", "ui-prototype-revised", ".agents", ".claude", "tools")
$deployFiles = Get-ChildItem -Path $root -Recurse -File -Force | Where-Object {
    $rel = $_.FullName.Substring($root.Length + 1)
    $top = $rel.Split('\')[0]
    -not ($excludeDirs -contains $top) -and ($rel -notlike "docs\build-log\*") -and ($rel -notlike "docs\sessions\*")
}
$fileCount = $deployFiles.Count
$limit = 100000
Write-Host "[INFO] 排除 node_modules 與開發目錄後之檔案總數（含目前 vendor）：$fileCount / $limit" -ForegroundColor Yellow
if ($fileCount -ge $limit) {
    Write-Error "檔案總數超過共用主機 100,000 上限！"
}
Write-Host "[PASS] 檔案總數合規（正式環境 composer install --no-dev 後檔案數將進一步減少）" -ForegroundColor Green

Write-Host ""
Write-Host "=== cPanel Cron Job 每日自動還原展示資料設定 ===" -ForegroundColor Cyan
Write-Host "0 4 * * * /usr/local/bin/php /home/<cpanel_user>/<app_dir>/artisan demo:reset >> /dev/null 2>&1"
