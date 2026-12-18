<?php

namespace App\Http\Controllers\Web;

use App\Models\PurchaseOrder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 企業後台採購單網頁控制器（列表、詳情、建單、簽核、退回重送、財務重送 ERP）。
 * 所有商業邏輯皆委派共用 Service 與 PurchaseOrderPolicy，控制器不寫計算或狀態機規則。
 */
class PurchaseOrderWebController extends WebBaseController
{
    /**
     * 採購簽核列表頁（MS4-T1 基礎骨架，MS4-T2 補齊 KPI、搜尋快篩與即時 SQL 效能條）。
     */
    public function index(Request $request): View
    {
        $layout = $this->sharedLayoutData($request, 'dashboard');
        $user = $layout['currentUser'];

        $orders = PurchaseOrder::query()
            ->with(['applicant', 'department'])
            ->visibleTo($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return view('orders.index', array_merge($layout, [
            'orders' => $orders,
        ]));
    }
}
