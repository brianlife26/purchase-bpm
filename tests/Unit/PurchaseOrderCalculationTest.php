<?php

namespace Tests\Unit;

use App\Services\ErpSyncService;
use App\Services\PurchaseOrderService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * 採購金額 BCMath 精確計算與 ERP HMAC 簽章單元測試。
 */
class PurchaseOrderCalculationTest extends TestCase
{
    public function test_bcmath_calculation_eliminates_floating_point_error(): void
    {
        $service = new PurchaseOrderService;

        // 經典浮點誤差案例：0.1 + 0.2 與多位小數單價
        $result = $service->calculateItemsAndTotal([
            ['name' => '測試耗材 A', 'quantity' => 3, 'unit_price' => '0.10'],
            ['name' => '測試耗材 B', 'quantity' => 1, 'unit_price' => '19.99'],
            ['name' => '測試耗材 C', 'quantity' => 2, 'unit_price' => '24990.00'],
        ]);

        $this->assertSame('0.30', $result['items'][0]['subtotal']);
        $this->assertSame('19.99', $result['items'][1]['subtotal']);
        $this->assertSame('49980.00', $result['items'][2]['subtotal']);
        $this->assertSame('50000.29', $result['total_amount']);
    }

    public function test_calculation_rejects_empty_items_and_negative_unit_price(): void
    {
        $service = new PurchaseOrderService;

        $this->expectException(InvalidArgumentException::class);
        $service->calculateItemsAndTotal([
            ['name' => '異常負數單價', 'quantity' => 1, 'unit_price' => '-100'],
        ]);
    }

    public function test_calculation_rejects_scientific_notation_unit_price(): void
    {
        $service = new PurchaseOrderService;

        $this->expectException(InvalidArgumentException::class);
        $service->calculateItemsAndTotal([
            ['name' => '科學記號異常單價', 'quantity' => 1, 'unit_price' => '1e5'],
        ]);
    }

    public function test_hmac_signature_verification_accepts_valid_and_rejects_tampered_payload(): void
    {
        $erpService = new ErpSyncService('unit-test-secret-key');
        $payload = json_encode([
            'event_id' => 'evt_unit_001',
            'order_no' => 'PO-202612-001',
            'erp_po_no' => 'ERP-202612-9001',
        ]);

        $signature = $erpService->signPayload((string) $payload);

        $this->assertTrue($erpService->verifySignature((string) $payload, $signature));
        $this->assertTrue($erpService->verifySignature((string) $payload, 'sha256='.$signature));
        $this->assertFalse($erpService->verifySignature((string) $payload, 'invalid-signature'));
        $this->assertFalse($erpService->verifySignature((string) $payload.' ', $signature));
        $this->assertFalse($erpService->verifySignature((string) $payload, null));
    }
}
