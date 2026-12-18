<?php

namespace App\Http\Requests\Api;

use App\Enums\PurchaseOrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 採購單列表查詢參數驗證（支援狀態篩選、關鍵字搜尋與游標分頁）。
 */
class ListPurchaseOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * 查詢參數驗證規則。
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** 依簽核狀態篩選（draft、pending_manager、pending_finance、approved、rejected）。 */
            'status' => [
                'nullable',
                'string',
                Rule::in(array_map(
                    static fn (PurchaseOrderStatus $status): string => $status->value,
                    PurchaseOrderStatus::cases()
                )),
            ],
            /** 依採購單號或採購事由關鍵字模糊搜尋。 */
            'search' => ['nullable', 'string', 'max:100'],
            /** 每頁筆數（預設 15，上限 100）。 */
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            /** 游標分頁指標（由上一頁回應的 meta.next_cursor 取得）。 */
            'cursor' => ['nullable', 'string'],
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
            'status.in' => '簽核狀態篩選值不合法。',
            'per_page.integer' => '每頁筆數須為整數。',
            'per_page.min' => '每頁筆數至少為 1 筆。',
            'per_page.max' => '每頁筆數最多不可超過 100 筆。',
        ];
    }
}
