@extends('layouts.app')

@section('title', '採購簽核列表')

@section('content')
    <div class="hint-strip" aria-live="polite">
        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <span>{{ $roleHint }}</span>
    </div>

    <div class="page-header">
        <div>
            <h1 class="page-title">採購簽核中心</h1>
            <p class="page-desc">員工申請採購，部門主管核准；滿 NT$ 50,000 再由財務主管複審，核准後自動拋轉入 ERP 系統。</p>
            <div class="tech-tags" aria-label="技術架構">
                <span class="badge mono">Laravel 13</span>
                <span class="badge mono">PHP 8.4</span>
                <span class="badge mono">MySQL 8</span>
                <span class="badge mono">REST API /api/v1</span>
                <span class="badge mono">OpenAPI 3.1</span>
                <span class="badge">網頁與 API 共用同一套規則</span>
            </div>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="{{ \Illuminate\Support\Facades\Route::has('web.security-lab.index') ? route('web.security-lab.index') : '#' }}" class="btn btn-secondary">看系統如何擋下異常操作</a>
            @if($canCreateOrder)
                <a href="{{ \Illuminate\Support\Facades\Route::has('web.orders.create') ? route('web.orders.create') : '#' }}" class="btn btn-primary">＋ 新增採購單</a>
            @endif
        </div>
    </div>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title">採購申請單列表（共 {{ $orders->count() }} 筆可見）</h2>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>單號</th>
                        <th>採購事由</th>
                        <th>申請人 / 部門</th>
                        <th style="text-align: right;">後端重算總額</th>
                        <th>簽核狀態</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($orders as $order)
                        <tr>
                            <td class="mono" style="font-weight: 700;">{{ $order->order_no }}</td>
                            <td>{{ $order->title }}</td>
                            <td>{{ $order->applicant?->name }} / {{ $order->department?->name }}</td>
                            <td class="num" style="text-align: right; font-weight: 700;">{{ \App\Http\Controllers\Web\WebBaseController::formatTwd($order->total_amount) }}</td>
                            <td><span class="badge">{{ $order->status->label() }}</span></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <div class="empty-state">
                                    <strong>目前沒有可見的採購單</strong>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
