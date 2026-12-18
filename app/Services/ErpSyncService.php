<?php

namespace App\Services;

use App\Enums\ApprovalAction;
use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\ApprovalLog;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * ERP 系統拋轉、HMAC-SHA256 驗簽、Webhook 冪等防重與財務手動重送服務。
 */
class ErpSyncService
{
    public const EVENT_TYPE_SYNCED = 'erp.po.synced';

    public function __construct(
        private readonly ?string $webhookSecret = null
    ) {}

    /**
     * 取得用於 HMAC-SHA256 驗簽的共用密鑰（經由 config/services.php 注入，相容 config:cache）。
     */
    public function getWebhookSecret(): string
    {
        if ($this->webhookSecret !== null && $this->webhookSecret !== '') {
            return $this->webhookSecret;
        }

        $configured = config('services.erp.webhook_secret');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        // 本機開發環境若尚未設定 ERP_WEBHOOK_SECRET，以該機獨立 APP_KEY 衍生（絕不使用公開硬編碼密鑰）
        if (app()->isLocal()) {
            $appKey = (string) config('app.key', '');
            if ($appKey !== '') {
                return hash_hmac('sha256', 'erp-webhook-local-fallback', $appKey);
            }
        }

        throw new RuntimeException('尚未設定 ERP_WEBHOOK_SECRET 環境變數，無法進行 Webhook 簽章驗證。');
    }

    /**
     * 產生指定原始請求內容的 HMAC-SHA256 簽章（十六進位字串）。
     */
    public function signPayload(string $rawPayload, ?string $secret = null): string
    {
        return hash_hmac('sha256', $rawPayload, $secret ?? $this->getWebhookSecret());
    }

    /**
     * 使用常數時間比對驗證外部 Webhook 請求的 HMAC-SHA256 簽章。
     */
    public function verifySignature(string $rawPayload, ?string $signature, ?string $secret = null): bool
    {
        if ($signature === null || trim($signature) === '') {
            return false;
        }

        $provided = trim($signature);
        if (str_starts_with($provided, 'sha256=')) {
            $provided = substr($provided, 7);
        }

        $expected = $this->signPayload($rawPayload, $secret);

        return hash_equals($expected, $provided);
    }

    /**
     * 簽核核准結案後（於 DB::afterCommit 中）觸發模擬拋轉並經由相同 HMAC 冪等管線寫回 ERP 單號。
     *
     * @return array<string, mixed>|null
     */
    public function dispatchAfterApproval(int $purchaseOrderId): ?array
    {
        /** @var PurchaseOrder|null $order */
        $order = PurchaseOrder::query()->find($purchaseOrderId);
        if ($order === null) {
            return null;
        }

        if ($order->status !== PurchaseOrderStatus::Approved) {
            return null;
        }

        if ($order->erp_sync_status === ErpSyncStatus::Synced && $order->erp_po_no !== null) {
            return null;
        }

        $nextAttempt = $order->erp_attempts + 1;
        $order->update([
            'erp_attempts' => $nextAttempt,
            'erp_sync_status' => ErpSyncStatus::Pending,
        ]);

        $erpPoNo = $this->generateSimulatedErpPoNo($order->id);
        $eventId = sprintf('evt_erp_%s_a%d', strtolower(str_replace('-', '_', $order->order_no)), $nextAttempt);

        $rawPayload = json_encode([
            'event_id' => $eventId,
            'order_no' => $order->order_no,
            'erp_po_no' => $erpPoNo,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $signature = $this->signPayload($rawPayload);

        return $this->handleWebhook($rawPayload, $signature);
    }

    /**
     * 處理 ERP 外部系統回呼通知：先驗證 HMAC-SHA256 簽章，再以 webhook_events.event_id 實作冪等防重。
     *
     * @return array{
     *     status: 'processed'|'duplicate',
     *     idempotent: bool,
     *     event_id: string,
     *     order_no: string,
     *     erp_po_no: string
     * }
     */
    public function handleWebhook(string $rawPayload, ?string $signature): array
    {
        if (! $this->verifySignature($rawPayload, $signature)) {
            throw new HttpException(401, 'Webhook HMAC-SHA256 簽章驗證失敗。');
        }

        $decoded = json_decode($rawPayload, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Webhook 請求內容必須為合法 JSON 物件。');
        }

        $eventId = trim((string) ($decoded['event_id'] ?? ''));
        $orderNo = trim((string) ($decoded['order_no'] ?? ''));
        $erpPoNo = trim((string) ($decoded['erp_po_no'] ?? ''));

        if ($eventId === '' || $orderNo === '' || $erpPoNo === '') {
            throw new InvalidArgumentException('Webhook 缺少必要欄位（event_id、order_no、erp_po_no）。');
        }

        $payloadHash = hash('sha256', $rawPayload);

        // 先快速檢查是否已處理過同一 event_id（冪等防重）
        if (WebhookEvent::query()->where('event_id', $eventId)->exists()) {
            return [
                'status' => 'duplicate',
                'idempotent' => true,
                'event_id' => $eventId,
                'order_no' => $orderNo,
                'erp_po_no' => $erpPoNo,
            ];
        }

        try {
            return DB::transaction(function () use ($eventId, $orderNo, $erpPoNo, $payloadHash): array {
                // 寫入事件防重表，依賴 event_id 唯一索引攔截高併發重複投遞
                $event = WebhookEvent::query()->create([
                    'event_id' => $eventId,
                    'event_type' => self::EVENT_TYPE_SYNCED,
                    'payload_hash' => $payloadHash,
                    'processed_at' => null,
                ]);

                /** @var PurchaseOrder $order */
                $order = PurchaseOrder::query()
                    ->where('order_no', $orderNo)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($order->status !== PurchaseOrderStatus::Approved) {
                    throw new HttpException(409, '採購單尚未核准結案，無法回寫 ERP 單號。');
                }

                $order->update([
                    'erp_po_no' => $erpPoNo,
                    'erp_sync_status' => ErpSyncStatus::Synced,
                    'erp_attempts' => max(1, $order->erp_attempts),
                    'erp_last_error' => null,
                ]);

                ApprovalLog::query()->create([
                    'purchase_order_id' => $order->id,
                    'actor_id' => null,
                    'actor_role' => 'system',
                    'action' => ApprovalAction::ErpSynced,
                    'from_status' => PurchaseOrderStatus::Approved->value,
                    'to_status' => PurchaseOrderStatus::Approved->value,
                    'revision' => $order->revision,
                    'comment' => "回傳 ERP 單號 {$erpPoNo}，重複通知只記一次（HMAC 驗簽・冪等事件 {$eventId}）。",
                    'meta' => [
                        'event_id' => $eventId,
                        'erp_po_no' => $erpPoNo,
                        'payload_hash' => $payloadHash,
                    ],
                ]);

                $event->update([
                    'processed_at' => now(),
                ]);

                return [
                    'status' => 'processed',
                    'idempotent' => false,
                    'event_id' => $eventId,
                    'order_no' => $order->order_no,
                    'erp_po_no' => $erpPoNo,
                ];
            });
        } catch (UniqueConstraintViolationException|QueryException $exception) {
            // 高併發下若同一 event_id 觸發唯一鍵衝突，視為冪等重複通知安全略過
            if (WebhookEvent::query()->where('event_id', $eventId)->exists()) {
                return [
                    'status' => 'duplicate',
                    'idempotent' => true,
                    'event_id' => $eventId,
                    'order_no' => $orderNo,
                    'erp_po_no' => $erpPoNo,
                ];
            }

            throw $exception;
        }
    }

    /**
     * 由財務主管對「已核准但 ERP 拋轉失敗」的採購單手動重新送出（不分金額）。
     *
     * @throws AuthorizationException
     */
    public function retryFailedSync(PurchaseOrder $order, User $actor): PurchaseOrder
    {
        if (! $actor->isFinance()) {
            throw new AuthorizationException('僅財務主管可手動重新送出至 ERP 系統。');
        }

        DB::transaction(function () use ($order, $actor): void {
            /** @var PurchaseOrder $locked */
            $locked = PurchaseOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PurchaseOrderStatus::Approved || $locked->erp_sync_status !== ErpSyncStatus::Failed) {
                throw new HttpException(409, '僅已核准且 ERP 拋轉失敗的採購單可手動重新送出。');
            }

            $locked->update([
                'erp_sync_status' => ErpSyncStatus::Pending,
                'erp_last_error' => null,
            ]);

            ApprovalLog::query()->create([
                'purchase_order_id' => $locked->id,
                'actor_id' => $actor->id,
                'actor_role' => $actor->role->value,
                'action' => ApprovalAction::ErpRetried,
                'from_status' => PurchaseOrderStatus::Approved->value,
                'to_status' => PurchaseOrderStatus::Approved->value,
                'revision' => $locked->revision,
                'comment' => '財務主管手動重新拋轉至 ERP 系統。',
                'meta' => [
                    'previous_attempts' => $locked->erp_attempts,
                ],
            ]);
        });

        // 交易外立即觸發模擬拋轉並完成回寫
        $this->dispatchAfterApproval($order->id);

        return $order->fresh(['items', 'applicant', 'department', 'approvalLogs']);
    }

    /**
     * 產生展示用模擬 ERP 單號（格式：ERP-YYYYMM-88XX）。
     */
    protected function generateSimulatedErpPoNo(int $orderId): string
    {
        return sprintf('ERP-%s-%04d', now()->format('Ym'), 8800 + $orderId);
    }
}
