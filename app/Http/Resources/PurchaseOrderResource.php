<?php

namespace App\Http\Resources;

use App\Models\PurchaseOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 採購單主單 JSON 資源格式（列表與詳情共用）。
 *
 * @mixin PurchaseOrder
 */
class PurchaseOrderResource extends JsonResource
{
    /**
     * 轉換採購單為標準 API 陣列。
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'order_no' => (string) $this->order_no,
            'title' => (string) $this->title,
            'total_amount' => (string) $this->total_amount,
            'attachments_count' => (int) $this->attachments_count,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'revision' => (int) $this->revision,
            'approval_route' => $this->approval_route ?? [],
            'erp_po_no' => $this->erp_po_no,
            'erp_sync_status' => $this->erp_sync_status?->value,
            'erp_sync_status_label' => $this->erp_sync_status?->label(),
            'erp_attempts' => (int) $this->erp_attempts,
            'erp_last_error' => $this->erp_last_error,
            'applicant' => $this->whenLoaded('applicant', function (): ?array {
                if ($this->applicant === null) {
                    return null;
                }

                return [
                    'id' => (int) $this->applicant->id,
                    'name' => (string) $this->applicant->name,
                    'email' => (string) $this->applicant->email,
                    'role' => $this->applicant->role->value,
                    'role_label' => $this->applicant->role->label(),
                ];
            }),
            'department' => $this->whenLoaded('department', function (): ?array {
                if ($this->department === null) {
                    return null;
                }

                return [
                    'id' => (int) $this->department->id,
                    'code' => (string) $this->department->code,
                    'name' => (string) $this->department->name,
                ];
            }),
            'items' => PurchaseOrderItemResource::collection($this->whenLoaded('items')),
            'approval_logs' => ApprovalLogResource::collection($this->whenLoaded('approvalLogs')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
