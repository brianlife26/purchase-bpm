<?php

namespace App\Http\Requests\Api;

use App\Models\PurchaseOrder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 退回採購單請求驗證（強制填寫退回原因）。
 * 先阻擋跨部門、一般員工與申請人自審等無權請求（403），保留狀態衝突由交易行鎖判斷（409）。
 */
class RejectPurchaseOrderRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var PurchaseOrder $purchaseOrder */
        $purchaseOrder = $this->route('purchaseOrder');
        $user = $this->user();

        $viewResponse = Gate::inspect('view', $purchaseOrder);
        if ($viewResponse->denied()) {
            return $viewResponse;
        }

        if ($user === null || $user->isEmployee()) {
            return Response::deny('一般員工無權退回採購單。');
        }

        if ($purchaseOrder->applicant_id === $user->id) {
            return Response::deny('申請人不可退回自己的採購單（職責分離原則）。');
        }

        if ($user->isManager() && $purchaseOrder->department_id !== $user->department_id) {
            return Response::deny('部門主管無權簽核跨部門採購單。');
        }

        return Response::allow();
    }

    /**
     * 退回欄位驗證規則。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 退回原因（必填）。 @example 金額逾五萬元請補附第二家供應商報價單 */
            'reason' => ['required', 'string', 'max:500'],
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
            'reason.required' => '退回採購單必須填寫退回原因。',
            'reason.max' => '退回原因長度不可超過 500 字。',
        ];
    }
}
