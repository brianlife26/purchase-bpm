<?php

namespace App\Http\Requests\Api;

use App\Models\PurchaseOrder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 退回採購單修改並重新送審請求驗證。
 * 僅原申請人本人可操作，且強制忽略前端總額並要求填寫修改說明。
 */
class ResubmitPurchaseOrderRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var PurchaseOrder $purchaseOrder */
        $purchaseOrder = $this->route('purchaseOrder');

        return Gate::inspect('resubmit', $purchaseOrder);
    }

    /**
     * 驗證前主動剝除任何前端夾帶的總額與小計欄位。
     */
    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (is_array($items)) {
            $sanitizedItems = array_map(static function (mixed $item): mixed {
                if (is_array($item)) {
                    unset($item['subtotal']);
                }

                return $item;
            }, $items);

            $this->merge(['items' => $sanitizedItems]);
        }

        $this->request->remove('total_amount');
        $this->request->remove('subtotal');
    }

    /**
     * 重送欄位驗證規則。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 採購事由標題。 @example 補附第二家報價單並調整採購規格 */
            'title' => ['required', 'string', 'max:200'],
            /** 報價單附件數量（預設 0）。 @example 2 */
            'attachments_count' => ['sometimes', 'integer', 'min:0', 'max:20'],
            /** 修改說明（必填，將寫入不可竄改簽核歷程）。 @example 已補齊兩家比價單並調降單價 */
            'note' => ['required', 'string', 'max:500'],
            /** 更新後的採購品項明細陣列（至少 1 筆）。 */
            'items' => ['required', 'array', 'min:1', 'max:50'],
            /** 品項名稱與規格。 */
            'items.*.name' => ['required', 'string', 'max:150'],
            /** 採購數量（正整數）。 */
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            /** 單價（非負數，支援至小數點後兩位）。 */
            'items.*.unit_price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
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
            'title.required' => '請填寫採購事由。',
            'note.required' => '退回修改重送須填寫修改說明。',
            'items.required' => '採購單至少須包含一筆品項明細。',
            'items.min' => '採購單至少須包含一筆品項明細。',
            'items.*.name.required' => '請填寫品項名稱與規格。',
            'items.*.quantity.required' => '請填寫品項數量。',
            'items.*.quantity.integer' => '品項數量須為正整數。',
            'items.*.quantity.min' => '品項數量至少為 1。',
            'items.*.unit_price.required' => '請填寫品項單價。',
            'items.*.unit_price.numeric' => '品項單價須為有效數字。',
            'items.*.unit_price.min' => '品項單價不得小於 0。',
        ];
    }
}
