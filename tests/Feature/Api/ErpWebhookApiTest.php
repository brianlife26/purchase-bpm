<?php

namespace Tests\Feature\Api;

use App\Enums\ApprovalAction;
use App\Enums\ErpSyncStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\ApprovalLog;
use App\Models\PurchaseOrder;
use App\Models\WebhookEvent;
use App\Services\ErpSyncService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ERP Webhook 端點（HMAC-SHA256 驗簽與連打三次冪等防重）與 OpenAPI 3.1 互動文件整合測試。
 */
class ErpWebhookApiTest extends TestCase
{
    use RefreshDatabase;

    private ErpSyncService $erpSyncService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->erpSyncService = app(ErpSyncService::class);
    }

    public function test_webhook_rejects_invalid_or_missing_signature_with_401(): void
    {
        $payload = json_encode([
            'event_id' => 'evt_invalid_sig_001',
            'order_no' => 'PO-202612-008',
            'erp_po_no' => 'ERP-202612-9901',
        ], JSON_THROW_ON_ERROR);

        // 缺少簽章標頭 -> 401
        $this->call(
            'POST',
            '/api/v1/webhooks/erp-sync',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $payload
        )->assertUnauthorized();

        // 簽章錯誤 -> 401
        $this->call(
            'POST',
            '/api/v1/webhooks/erp-sync',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WEBHOOK_SIGNATURE' => 'tampered-invalid-signature',
            ],
            $payload
        )->assertUnauthorized();
    }

    public function test_webhook_validates_required_fields_with_422(): void
    {
        $payload = json_encode([
            'event_id' => 'evt_missing_field_001',
            'order_no' => 'PO-202612-008',
        ], JSON_THROW_ON_ERROR);

        $signature = $this->erpSyncService->signPayload($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/erp-sync',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            ],
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors(['erp_po_no']);
    }

    public function test_webhook_triple_delivery_is_idempotent_and_writes_single_audit_log(): void
    {
        $failedOrder = PurchaseOrder::query()
            ->where('erp_sync_status', ErpSyncStatus::Failed->value)
            ->firstOrFail();

        $eventId = 'evt_api_triple_idempotent_001';
        $payload = json_encode([
            'event_id' => $eventId,
            'order_no' => $failedOrder->order_no,
            'erp_po_no' => 'ERP-202612-9988',
        ], JSON_THROW_ON_ERROR);

        $signature = $this->erpSyncService->signPayload($payload);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        ];

        // 第 1 次：成功寫回 ERP 單號與簽核紀錄
        $this->call('POST', '/api/v1/webhooks/erp-sync', [], [], [], $server, $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.idempotent', false)
            ->assertJsonPath('data.erp_po_no', 'ERP-202612-9988');

        // 第 2 次：相同 event_id 冪等略過
        $this->call('POST', '/api/v1/webhooks/erp-sync', [], [], [], $server, $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'duplicate')
            ->assertJsonPath('data.idempotent', true);

        // 第 3 次：相同 event_id 再次冪等略過
        $this->call('POST', '/api/v1/webhooks/erp-sync', [], [], [], $server, $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'duplicate')
            ->assertJsonPath('data.idempotent', true);

        $failedOrder->refresh();
        $this->assertSame('ERP-202612-9988', $failedOrder->erp_po_no);
        $this->assertSame(ErpSyncStatus::Synced, $failedOrder->erp_sync_status);

        // 確認 webhook_events 與 erp_synced 稽核紀錄皆只寫入 1 筆
        $this->assertSame(1, WebhookEvent::query()->where('event_id', $eventId)->count());
        $this->assertSame(
            1,
            ApprovalLog::query()
                ->where('purchase_order_id', $failedOrder->id)
                ->where('action', ApprovalAction::ErpSynced->value)
                ->count()
        );
    }

    public function test_webhook_rejects_unapproved_order_with_409(): void
    {
        $pendingOrder = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::PendingManager->value)
            ->firstOrFail();

        $payload = json_encode([
            'event_id' => 'evt_unapproved_conflict_001',
            'order_no' => $pendingOrder->order_no,
            'erp_po_no' => 'ERP-202612-9977',
        ], JSON_THROW_ON_ERROR);

        $signature = $this->erpSyncService->signPayload($payload);

        $this->call(
            'POST',
            '/api/v1/webhooks/erp-sync',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            ],
            $payload
        )->assertConflict();
    }

    public function test_openapi_docs_endpoints_return_200_and_list_all_eight_endpoints(): void
    {
        $this->get('/docs/api')->assertOk();

        $docResponse = $this->getJson('/docs/api.json')->assertOk();
        $doc = $docResponse->json();

        $this->assertStringStartsWith('3.1', (string) ($doc['openapi'] ?? ''));

        $paths = $doc['paths'] ?? [];
        $this->assertArrayHasKey('/v1/purchase-orders', $paths);
        $this->assertArrayHasKey('get', $paths['/v1/purchase-orders']);
        $this->assertArrayHasKey('post', $paths['/v1/purchase-orders']);
        $this->assertArrayHasKey('/v1/purchase-orders/{purchaseOrder}', $paths);
        $this->assertArrayHasKey('get', $paths['/v1/purchase-orders/{purchaseOrder}']);
        $this->assertArrayHasKey('/v1/purchase-orders/{purchaseOrder}/resubmit', $paths);
        $this->assertArrayHasKey('put', $paths['/v1/purchase-orders/{purchaseOrder}/resubmit']);
        $this->assertArrayHasKey('/v1/purchase-orders/{purchaseOrder}/approve', $paths);
        $this->assertArrayHasKey('post', $paths['/v1/purchase-orders/{purchaseOrder}/approve']);
        $this->assertArrayHasKey('/v1/purchase-orders/{purchaseOrder}/reject', $paths);
        $this->assertArrayHasKey('post', $paths['/v1/purchase-orders/{purchaseOrder}/reject']);
        $this->assertArrayHasKey('/v1/purchase-orders/{purchaseOrder}/erp-retry', $paths);
        $this->assertArrayHasKey('post', $paths['/v1/purchase-orders/{purchaseOrder}/erp-retry']);
        $this->assertArrayHasKey('/v1/webhooks/erp-sync', $paths);
        $this->assertArrayHasKey('post', $paths['/v1/webhooks/erp-sync']);
    }
}
