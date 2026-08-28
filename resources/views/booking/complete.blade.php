@extends('layouts.app')
@section('title', '予約完了')
@section('content')
<div class="card complete-box">
  <h1>ご予約を受け付けました</h1>
  <p>予約番号</p>
  <p class="code">{{ $reservation->code }}</p>
  <dl class="detail" style="max-width:420px;margin:20px auto;text-align:left">
    <dt>メニュー</dt><dd>{{ $reservation->service->name }}</dd>
    <dt>日時</dt><dd>{{ $reservation->date->isoFormat('YYYY年M月D日(ddd)') }} {{ $reservation->starts_at }}〜{{ $reservation->ends_at }}</dd>
    <dt>お名前</dt><dd>{{ $reservation->customer->name }} 様</dd>
    <dt>料金</dt><dd>¥{{ number_format($reservation->service->price) }}（税込）</dd>
  </dl>
  <p class="disclaimer">
    確認メールを送信しました（デモのため実送信はせず、管理画面の「送信メール」に記録されます）。
  </p>
  <a class="btn secondary" href="{{ route('booking.index') }}">トップへ戻る</a>
</div>
@endsection
