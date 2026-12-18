<?php

namespace App\Http\Requests\Api;

use App\Models\PurchaseOrder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 核准採購單請求驗證。
 * 先阻擋跨部門與不可檢視單據的越權請求（403），再由核心服務在交易行鎖內精確區分 403 與 409 連點衝突。
 */
class ApprovePurchaseOrderRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var PurchaseOrder $purchaseOrder */
        $purchaseOrder = $this->route('purchaseOrder');

        return Gate::inspect('view', $purchaseOrder);
    }

    /**
     * 核准欄位驗證規則。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 簽核意見（選填）。 @example 預算內核准，請依流程辦理 */
            'comment' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * 自訂繁體中文驗證錯誤訊息。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'comment.max' => '簽核意見長度不可超過 500 字。',
        ];
    }
}
