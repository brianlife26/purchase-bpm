@extends('layouts.app')

@section('title', '無權限檢視此採購單')

@section('content')
    <section class="card">
        <div class="empty-state">
            <strong>找不到這張採購單，或你目前的身分無權檢視</strong>
            <div style="margin-bottom: 14px;">
                每個人只看得到自己該看的單；別部門或別人的單，連存不存在都不會透露（<code class="mono">PurchaseOrderPolicy</code>）。
            </div>
            <a href="{{ route('web.orders.index') }}" class="btn btn-sm btn-primary">← 返回列表</a>
        </div>
    </section>
@endsection
