@extends('layouts.app')
@section('title', 'メニュー選択')
@section('content')
<h1>Web予約</h1>
<p class="disclaimer">ご希望のメニューをお選びください。営業時間 10:00〜19:00 / 定休日 月曜</p>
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
