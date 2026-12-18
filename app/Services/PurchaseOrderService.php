<?php

namespace App\Services;

use App\Enums\ApprovalAction;
use App\Enums\PurchaseOrderStatus;
use App\Enums\UserRole;
use App\Models\ApprovalLog;
use App\Models\ApprovalRule;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 採購單建立、BCMath 精確重算、簽核路線鎖定與退回修改重送核心服務。
 */
class PurchaseOrderService
{
    /**
     * 使用 PHP BCMath 精確計算所有品項小計與採購總金額，
     * 嚴格無視任何前端傳入的總額或小計欄位，杜絕浮點誤差與改價繞關。
     *
     * @param  array<int, array{name: string, quantity: int|string, unit_price: int|float|string}>  $rawItems
     * @return array{
     *     items: array<int, array{name: string, quantity: int, unit_price: string, subtotal: string}>,
     *     total_amount: string
     * }
     */
    public function calculateItemsAndTotal(array $rawItems): array
    {
        if (count($rawItems) === 0) {
            throw new InvalidArgumentException('採購單至少須包含一筆品項明細。');
        }

        $totalAmount = '0.00';
        $normalizedItems = [];

        foreach ($rawItems as $index => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
            $rawUnitPrice = $item['unit_price'] ?? null;

            if ($name === '') {
                throw new InvalidArgumentException('第 '.($index + 1).' 筆品項名稱不得為空。');
            }

            if ($quantity === false || $quantity < 1) {
                throw new InvalidArgumentException('第 '.($index + 1).' 筆品項數量須為正整數。');
            }

            $rawPriceStr = is_int($rawUnitPrice) || is_float($rawUnitPrice) || is_string($rawUnitPrice)
                ? trim((string) $rawUnitPrice)
                : '';

            // 嚴格限定十進位數字（最多兩位小數），拒絕科學記號（如 1e5）與負數以免 BCMath 拋出 ValueError
            if ($rawPriceStr === '' || preg_match('/^\d+(\.\d{1,2})?$/', $rawPriceStr) !== 1) {
                throw new InvalidArgumentException('第 '.($index + 1).' 筆品項單價須為非負十進位數字（最多兩位小數）。');
            }

            // 正規化為小數點後兩位定點數字串
            $unitPrice = bcadd($rawPriceStr, '0', 2);

            $subtotal = bcmul((string) $quantity, $unitPrice, 2);
            $totalAmount = bcadd($totalAmount, $subtotal, 2);

            $normalizedItems[] = [
                'name' => $name,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
            ];
        }

        return [
            'items' => $normalizedItems,
            'total_amount' => $totalAmount,
        ];
    }

    /**
     * 依核決權限規則表與申請人角色決定簽核路線（實作職責分離 SoD 向上跳關）。
     * 送審後鎖定於 purchase_orders.approval_route，簽核途中不因規則異動而重算。
     *
     * @return array{route: array<int, string>, sod_skipped: bool}
     */
    public function resolveApprovalRoute(string $totalAmount, User $applicant): array
    {
        $rules = ApprovalRule::query()->activeOrdered()->get();

        // 若規則表尚未初始化，提供與 SDD 一致的保底規則
        if ($rules->isEmpty()) {
            $baseRoute = [UserRole::Manager->value];
            if (bccomp($totalAmount, '50000.00', 2) >= 0) {
                $baseRoute[] = UserRole::Finance->value;
            }
        } else {
            $baseRoute = $rules
                ->filter(fn (ApprovalRule $rule): bool => bccomp($totalAmount, (string) $rule->min_amount, 2) >= 0)
                ->map(fn (ApprovalRule $rule): string => $rule->approver_role->value)
                ->values()
                ->all();
        }

        $applicantRole = $applicant->role->value;
        $filteredRoute = array_values(array_filter(
            $baseRoute,
            fn (string $role): bool => $role !== $applicantRole
        ));

        $sodSkipped = count($filteredRoute) < count($baseRoute);

        // 若申請人跳過自己關卡後已無剩餘關卡（例如部門主管自提未滿五萬小額單），自動向上升級交由財務主管複審
        if ($filteredRoute === []) {
            $filteredRoute = [UserRole::Finance->value];
            $sodSkipped = true;
        }

        return [
            'route' => $filteredRoute,
            'sod_skipped' => $sodSkipped,
        ];
    }

    /**
     * 建立採購單並立即送審（自動 BCMath 重算金額、鎖定簽核路線、寫入首筆 Audit Log）。
     *
     * @param  array{
     *     title: string,
     *     attachments_count?: int,
     *     comment?: string|null,
     *     items: array<int, array{name: string, quantity: int|string, unit_price: int|float|string}>
     * }  $data
     *
     * @throws AuthorizationException
     */
    public function createAndSubmit(User $applicant, array $data): PurchaseOrder
    {
        if ($applicant->isFinance()) {
            throw new AuthorizationException('展示環境不開放財務主管建立採購單。');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('採購事由不得為空。');
        }

        $attachmentsCount = max(0, (int) ($data['attachments_count'] ?? 0));
        $comment = isset($data['comment']) ? trim((string) $data['comment']) : null;

        // 無視 $data 中任何前端 total_amount，一律由明細重算
        $calculated = $this->calculateItemsAndTotal($data['items'] ?? []);

        return DB::transaction(function () use ($applicant, $title, $attachmentsCount, $comment, $calculated): PurchaseOrder {
            $routeInfo = $this->resolveApprovalRoute($calculated['total_amount'], $applicant);
            $route = $routeInfo['route'];
            $sodSkipped = $routeInfo['sod_skipped'];
            $firstStatus = PurchaseOrderStatus::forApproverRole($route[0]);

            $order = PurchaseOrder::query()->create([
                'order_no' => $this->generateOrderNo(),
                'applicant_id' => $applicant->id,
                'department_id' => $applicant->department_id,
                'title' => $title,
                'total_amount' => $calculated['total_amount'],
                'attachments_count' => $attachmentsCount,
                'status' => $firstStatus,
                'revision' => 1,
                'approval_route' => $route,
            ]);

            foreach ($calculated['items'] as $item) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $order->id,
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $item['subtotal'],
                ]);
            }

            $action = $sodSkipped
                ? ApprovalAction::SubmittedSodSkipped
                : ApprovalAction::Submitted;

            $defaultComment = $sodSkipped
                ? '申請人為部門主管，依職責分離（SoD）自動跳過部門主管關並直送財務主管複審。'
                : '送出採購申請。';

            ApprovalLog::query()->create([
                'purchase_order_id' => $order->id,
                'actor_id' => $applicant->id,
                'actor_role' => $applicant->role->value,
                'action' => $action,
                'from_status' => PurchaseOrderStatus::Draft->value,
                'to_status' => $firstStatus->value,
                'revision' => 1,
                'comment' => $comment !== null && $comment !== '' ? $comment : $defaultComment,
                'meta' => [
                    'route' => $route,
                    'sod_skipped' => $sodSkipped,
                    'total_amount' => $calculated['total_amount'],
                ],
            ]);

            return $order->fresh(['items', 'applicant', 'department', 'approvalLogs']);
        });
    }

    /**
     * 退回單據由原申請人修改並重新送審：
     * 版次加一、依最新金額重算並鎖定路線、從第一關重走，歷史簽核紀錄完整保留並記錄前後差異。
     *
     * @param  array{
     *     title: string,
     *     attachments_count?: int,
     *     note: string,
     *     items: array<int, array{name: string, quantity: int|string, unit_price: int|float|string}>
     * }  $data
     *
     * @throws AuthorizationException
     */
    public function resubmit(PurchaseOrder $order, User $actor, array $data): PurchaseOrder
    {
        $note = trim((string) ($data['note'] ?? ''));
        if ($note === '') {
            throw new InvalidArgumentException('退回修改重送須填寫修改說明。');
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('採購事由不得為空。');
        }

        $attachmentsCount = max(0, (int) ($data['attachments_count'] ?? 0));
        $calculated = $this->calculateItemsAndTotal($data['items'] ?? []);

        return DB::transaction(function () use ($order, $actor, $title, $attachmentsCount, $note, $calculated): PurchaseOrder {
            /** @var PurchaseOrder $locked */
            $locked = PurchaseOrder::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->applicant_id !== $actor->id) {
                throw new AuthorizationException('僅原申請人本人可修改並重新送審此採購單。');
            }

            if ($locked->status !== PurchaseOrderStatus::Rejected) {
                throw new HttpException(409, '僅已退回待修改狀態的採購單可重新送審。');
            }

            // 保存修改前快照以利稽核對照
            $beforeSnapshot = [
                'title' => $locked->title,
                'total_amount' => (string) $locked->total_amount,
                'attachments_count' => $locked->attachments_count,
                'route' => $locked->approval_route,
            ];

            $routeInfo = $this->resolveApprovalRoute($calculated['total_amount'], $actor);
            $newRoute = $routeInfo['route'];
            $firstStatus = PurchaseOrderStatus::forApproverRole($newRoute[0]);
            $newRevision = $locked->revision + 1;

            $locked->update([
                'title' => $title,
                'total_amount' => $calculated['total_amount'],
                'attachments_count' => $attachmentsCount,
                'status' => $firstStatus,
                'revision' => $newRevision,
                'approval_route' => $newRoute,
            ]);

            // 重建明細列（先刪後建，避免殘留舊品項）
            $locked->items()->delete();
            foreach ($calculated['items'] as $item) {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $locked->id,
                    'name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'subtotal' => $item['subtotal'],
                ]);
            }

            // 不可竄改 Audit Log：僅新增紀錄，完整保留修改前後金額與路線差異
            ApprovalLog::query()->create([
                'purchase_order_id' => $locked->id,
                'actor_id' => $actor->id,
                'actor_role' => $actor->role->value,
                'action' => ApprovalAction::Resubmitted,
                'from_status' => PurchaseOrderStatus::Rejected->value,
                'to_status' => $firstStatus->value,
                'revision' => $newRevision,
                'comment' => $note,
                'meta' => [
                    'before' => $beforeSnapshot,
                    'after' => [
                        'title' => $title,
                        'total_amount' => $calculated['total_amount'],
                        'attachments_count' => $attachmentsCount,
                        'route' => $newRoute,
                    ],
                    'sod_skipped' => $routeInfo['sod_skipped'],
                ],
            ]);

            return $locked->fresh(['items', 'applicant', 'department', 'approvalLogs']);
        });
    }

    /**
     * 產生當月流水採購單號（格式：PO-YYYYMM-NNN）。
     */
    protected function generateOrderNo(): string
    {
        $prefix = 'PO-'.now()->format('Ym').'-';

        $latestOrderNo = PurchaseOrder::query()
            ->where('order_no', 'like', $prefix.'%')
            ->lockForUpdate()
            ->orderByDesc('order_no')
            ->value('order_no');

        $nextSequence = 1;
        if (is_string($latestOrderNo) && str_starts_with($latestOrderNo, $prefix)) {
            $suffix = substr($latestOrderNo, strlen($prefix));
            if (ctype_digit($suffix)) {
                $nextSequence = ((int) $suffix) + 1;
            }
        }

        return $prefix.str_pad((string) $nextSequence, 3, '0', STR_PAD_LEFT);
    }
}
