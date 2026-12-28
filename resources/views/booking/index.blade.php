@extends('layouts.app')
@section('title', 'メニュー選択')
@section('content')
<h1>Web予約</h1>
<p class="disclaimer">ご希望のメニューをお選びください。営業時間 10:00〜19:00 / 定休日 月曜</p>
@if (\App\Services\Line\Liff::enabled() && ! $lineUser)
  <p class="disclaimer">
    <a class="btn small line" href="{{ \App\Services\Line\Liff::url() }}">LINEで予約する</a><br>
    受付・確定・前日のお知らせがLINEに届き、キャンセルもLINEからできます。
  </p>
@endif
@if (config('line.add_friend_url') && ! $lineUser)
  <p class="disclaimer">
    <a href="{{ config('line.add_friend_url') }}" target="_blank" rel="noopener">公式LINE（デモ）を友だち追加</a>
    すると、AIが空き状況やメニューのご質問にお答えします。
  </p>
@endif
<div class="menu-list">
  @foreach ($services as $service)
    <div class="menu-item">
      <div>
        <div class="name">{{ $service->name }}</div>
        <div class="meta">{{ $service->description }}（所要 {{ $service->duration_minutes }}分）</div>
      </div>
      <div style="display:flex;align-items:center;gap:14px">
        <span class="price">¥{{ number_format($service->price) }}</span>
        <a class="btn" href="{{ route('booking.slots', $service) }}">空き枠を見る</a>
      </div>
    </div>
  @endforeach
</div>
@endsection
