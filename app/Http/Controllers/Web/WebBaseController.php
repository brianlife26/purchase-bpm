<?php

namespace App\Http\Controllers\Web;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * 企業後台網頁共用基礎控制器。
 * 統一管理展示環境的三角色切換（Session）、目前身分解析與共用雙欄版面資料。
 */
abstract class WebBaseController extends Controller
{
    public const DEMO_ROLE_SESSION_KEY = 'demo_role';

    /**
     * 展示環境可切換的三個體驗角色對照表（對應 DemoDataSeeder 預設帳號）。
     *
     * @return array<string, array{key: string, email: string, label: string, avatar: string, hint: string}>
     */
    public static function demoRoleDefinitions(): array
    {
        return [
            'employee' => [
                'key' => 'employee',
                'email' => 'chen@example.com',
                'label' => '一般員工',
                'avatar' => '陳',
                'hint' => '你現在是一般員工陳小明，只看得到自己申請的單。可以按「新增採購單」，再按「帶入範例品項」送出一張申請。',
            ],
            'manager' => [
                'key' => 'manager',
                'email' => 'lin@example.com',
                'label' => '部門主管',
                'avatar' => '林',
                'hint' => '你現在是業務部主管林志強，看得到業務部的單。點 PO-202612-001 試著核准，金額滿 5 萬會自動轉給財務。',
            ],
            'finance' => [
                'key' => 'finance',
                'email' => 'wang@example.com',
                'label' => '財務主管',
                'avatar' => '王',
                'hint' => '你現在是財務主管王美玲，負責複審 5 萬以上的單，各部門的都看得到。',
            ],
        ];
    }

    /**
     * 解析目前網頁操作的使用者身分（支援展示 Session 切換與測試 actingAs）。
     * 權限把關統一走 Gate::forUser($user)，不主動覆寫 Auth guard 以避免同程序多請求狀態殘留。
     */
    protected function resolveCurrentUser(Request $request): User
    {
        $definitions = self::demoRoleDefinitions();
        $sessionRole = $request->session()->get(self::DEMO_ROLE_SESSION_KEY);

        // 若未透過展示 Session 指定角色，且已透過 Auth::actingAs 登入，優先採用已登入使用者
        $authenticated = $request->user();
        if (! is_string($sessionRole) && $authenticated instanceof User) {
            $authenticated->loadMissing('department');

            return $authenticated;
        }

        $roleKey = is_string($sessionRole) && array_key_exists($sessionRole, $definitions)
            ? $sessionRole
            : 'manager';

        $targetEmail = $definitions[$roleKey]['email'];

        $user = User::query()
            ->with('department')
            ->where('email', $targetEmail)
            ->first();

        // 若資料庫中尚未有對應預設帳號（例如測試只建立自訂使用者），退回第一個同角色或任意使用者
        if ($user === null) {
            $user = User::query()
                ->with('department')
                ->where('role', $roleKey)
                ->first()
                ?? User::query()->with('department')->firstOrFail();
        }

        return $user;
    }

    /**
     * 取得目前使用者對應的頁頂角色鍵值（employee / manager / finance）。
     */
    protected function resolveRoleKey(User $user): string
    {
        return match ($user->role) {
            UserRole::Employee => 'employee',
            UserRole::Manager => 'manager',
            UserRole::Finance => 'finance',
            default => 'manager',
        };
    }

    /**
     * 組裝雙欄 Layout 所需的共用視圖變數。
     *
     * @return array<string, mixed>
     */
    protected function sharedLayoutData(Request $request, string $activeNav): array
    {
        $user = $this->resolveCurrentUser($request);
        $roleKey = $this->resolveRoleKey($user);
        $definitions = self::demoRoleDefinitions();
        $roleDef = $definitions[$roleKey] ?? $definitions['manager'];

        $firstVisibleOrderId = PurchaseOrder::query()
            ->visibleTo($user)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('id');

        $avatar = mb_substr($user->name, 0, 1) ?: $roleDef['avatar'];

        return [
            'currentUser' => $user,
            'currentRoleKey' => $roleKey,
            'currentAvatar' => $avatar,
            'roleHint' => $roleDef['hint'],
            'demoRoles' => $definitions,
            'canCreateOrder' => Gate::forUser($user)->allows('create', PurchaseOrder::class),
            'firstVisibleOrderId' => $firstVisibleOrderId,
            'activeNav' => $activeNav,
        ];
    }

    /**
     * 將後端定點數字串格式化為台幣千分位顯示（例如 NT$ 85,000）。
     */
    public static function formatTwd(string|int|float $amount): string
    {
        $numeric = (float) $amount;
        $hasFraction = abs($numeric - floor($numeric)) > 0.00001;

        return 'NT$ '.number_format($numeric, $hasFraction ? 2 : 0);
    }
}
