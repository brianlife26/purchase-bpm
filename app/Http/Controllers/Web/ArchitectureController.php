<?php

namespace App\Http\Controllers\Web;

use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 系統架構與上線 12 項品質檢查清單控制器。
 */
class ArchitectureController extends WebBaseController
{
    /**
     * 顯示系統架構總覽與 12 項品質檢查清單頁。
     */
    public function index(Request $request): View
    {
        $layout = $this->sharedLayoutData($request, 'arch');

        $gates = [
            [1, '安全與權限', '機密與個資隔離', '.env 排除於版本控制外，線上展示全採範例假資料', 'PASS'],
            [2, '安全與權限', '權限把關與金額重算', '全站與 API 受 PurchaseOrderPolicy 保護防越權，金額由後端 BCMath 重算', 'PASS'],
            [3, '安全與權限', '環境與套件安全修補', '鎖定 composer.lock，PHP 8.4 關閉 session.upload_progress.enabled = 0，本機與 GitHub Actions CI 執行 composer audit 無已知漏洞', 'PASS'],
            [4, '安全與權限', '環境金鑰分離管理', '開發與正式金鑰分離，Webhook 密鑰走環境變數注入', 'PASS'],
            [5, '品質與可靠', '自動化測試驗證', 'PHPUnit 44 項測試（324 assertions）全數通過，涵蓋越權、改價、連點、科學記號與冪等負向案例，並納入 GitHub Actions CI 自動把關', 'PASS'],
            [6, '品質與可靠', '併發鎖定與防重送', '簽核具 DB::transaction ＋ lockForUpdate() 行鎖，ERP 回呼具 event_id 唯一鍵冪等防重', 'PASS'],
            [7, '品質與可靠', '退版與資料遷移保護', '採一里程碑一分支 GitHub Flow，資料庫變更遵守向前相容原則', 'PASS'],
            [8, '品質與可靠', '異常邊界實測', '非法狀態跳關、空明細、缺退回原因與跨部門請求皆實測拒絕（403 / 409 / 422）', 'PASS'],
            [9, '部署與維運', '發版後健康檢查', '提供 /up 健康檢查端點與核心簽核流程上線驗證清單', 'PASS'],
            [10, '部署與維運', '主機資源邊界合規', '已實測排除 node_modules/ 後總檔數 10,026（遠低於 10 萬上限，--no-dev 後更少）、public/.htaccess 無重複 HTTPS 轉址、備妥每日 demo:reset Cron 腳本', 'PASS'],
            [11, '部署與維運', '操作稽核與日誌脫敏', '所有簽核異動寫入不可竄改 approval_logs 軌跡表，Model 禁止 update／delete', 'PASS'],
            [12, '部署與維運', '完整文件與人工核准', 'README.md、無聲操作展示動圖、SDD、/docs/api OpenAPI 3.1 與 cPanel 維運指引皆已就緒，最終正式上線由系統負責人核准', 'PASS'],
        ];

        return view('architecture.index', array_merge($layout, [
            'gates' => $gates,
        ]));
    }
}
