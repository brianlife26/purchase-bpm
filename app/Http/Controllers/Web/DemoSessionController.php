<?php

namespace App\Http\Controllers\Web;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

/**
 * 互動展示環境控制：頁頂三角色切換與重置預設範例資料。
 */
class DemoSessionController extends WebBaseController
{
    /**
     * 切換展示體驗角色，預設一律導回採購列表頁並依新角色權限過濾。
     * 僅詳情頁內部的「一鍵切換為主管／財務／申請人」可附帶同站內路徑返回原單據。
     */
    public function switchRole(Request $request): RedirectResponse
    {
        $definitions = self::demoRoleDefinitions();

        $validated = $request->validate([
            'role' => ['required', 'string', 'in:employee,manager,finance'],
            'redirect_to' => ['nullable', 'string', 'max:255'],
        ]);

        $roleKey = $validated['role'];
        $request->session()->put(self::DEMO_ROLE_SESSION_KEY, $roleKey);

        // 若原本有 Auth session 登入狀態，同步登出以免覆蓋展示角色切換
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        $targetUser = User::query()->where('email', $definitions[$roleKey]['email'])->first();
        $displayName = $targetUser?->name ?? $definitions[$roleKey]['label'];
        $roleLabel = $definitions[$roleKey]['label'];

        $redirectTo = $validated['redirect_to'] ?? null;
        if (is_string($redirectTo) && str_starts_with($redirectTo, '/') && ! str_starts_with($redirectTo, '//')) {
            return redirect($redirectTo)
                ->with('toast', "已切換為「{$displayName}（{$roleLabel}）」");
        }

        return redirect()
            ->route('web.orders.index')
            ->with('toast', "已切換為「{$displayName}（{$roleLabel}）」");
    }

    /**
     * 還原展示環境回預設八筆範例採購單與核決權限規則（保留目前主題配色）。
     */
    public function reset(Request $request): RedirectResponse
    {
        Artisan::call('demo:reset');

        return redirect()
            ->route('web.orders.index')
            ->with('toast', '已還原預設 8 筆展示範例資料');
    }
}
