<?php

namespace App\Http\Resources;

use App\Models\ApprovalLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 不可竄改簽核歷程（Audit Log）JSON 資源格式。
 *
 * @mixin ApprovalLog
 */
class ApprovalLogResource extends JsonResource
{
    /**
     * 轉換簽核歷程為標準 API 陣列。
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'actor' => $this->whenLoaded('actor', function (): ?array {
                if ($this->actor === null) {
                    return null;
                }

                return [
                    'id' => (int) $this->actor->id,
                    'name' => (string) $this->actor->name,
                    'role' => $this->actor->role->value,
                ];
            }),
            'actor_role' => (string) $this->actor_role,
            'action' => $this->action->value,
            'action_label' => $this->action->label(),
            'from_status' => $this->from_status,
            'to_status' => (string) $this->to_status,
            'revision' => (int) $this->revision,
            'comment' => $this->comment,
            'meta' => $this->meta,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
