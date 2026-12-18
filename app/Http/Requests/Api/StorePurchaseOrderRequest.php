<?php

namespace App\Http\Requests\Api;

use App\Models\PurchaseOrder;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 建立採購單請求驗證。
 * 嚴格忽略並移除任何前端傳入的 total_amount 與 subtotal 欄位，一律由後端 BCMath 重算。
 */
class StorePurchaseOrderRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('create', PurchaseOrder::class);
    }

    /**
     * 驗證前主動剝除任何前端夾帶的總額與小計欄位，防止改價繞關。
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
     * 建單欄位驗證規則。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 採購事由標題。 @example 研發測試伺服器與 SSD 擴充 */
            'title' => ['required', 'string', 'max:200'],
            /** 報價單附件數量（預設 0）。 @example 2 */
            'attachments_count' => ['sometimes', 'integer', 'min:0', 'max:20'],
            /** 送審備註（選填）。 @example 專案壓測環境需求 */
            'comment' => ['nullable', 'string', 'max:500'],
            /** 採購品項明細陣列（至少 1 筆）。 */
            'items' => ['required', 'array', 'min:1', 'max:50'],
            /** 品項名稱與規格。 @example 企業級 NVMe SSD 2TB */
            'items.*.name' => ['required', 'string', 'max:150'],
            /** 採購數量（正整數）。 @example 4 */
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            /** 單價（非負數，支援至小數點後兩位）。 @example 15000.00 */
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
