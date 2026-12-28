@extends('layouts.app')
@section('title', 'お客様情報の入力')
@section('content')
<h1>お客様情報の入力</h1>

<div class="card">
  <dl class="detail">
    <dt>メニュー</dt><dd>{{ $service->name }}（¥{{ number_format($service->price) }}）</dd>
    <dt>日時</dt><dd>{{ \Carbon\CarbonImmutable::parse($date)->isoFormat('YYYY年M月D日(ddd)') }} {{ $time }}〜</dd>
  </dl>
</div>

@if ($errors->any())
  <ul class="errors">
    @foreach ($errors->all() as $error)
      <li>{{ $error }}</li>
    @endforeach
  </ul>
@endif

<div class="card">
  <form class="stack" method="POST" action="{{ route('booking.store', $service) }}">
    @csrf
    <input type="hidden" name="date" value="{{ $date }}">
    <input type="hidden" name="time" value="{{ $time }}">

    @if ($lineUser)
      <p class="disclaimer">
        {{ $lineUser->booking_profile ? '前回の入力内容' : 'LINEの表示名' }}を入れてあります。
        入力した内容は、だれでも見られるデモの管理画面に表示されます。<strong>本名の場合は、架空の名前に書き換えてください。</strong>
      </p>
    @endif

    <label class="required" for="name">お名前</label>
    <input type="text" id="name" name="name" value="{{ old('name', $defaults['name'] ?? '') }}" required maxlength="50">

    <label for="kana">フリガナ</label>
    <input type="text" id="kana" name="kana" value="{{ old('kana', $defaults['kana'] ?? '') }}" maxlength="50">

    <label class="required" for="phone">電話番号</label>
    <input type="tel" id="phone" name="phone" value="{{ old('phone', $defaults['phone'] ?? '') }}" required maxlength="20"
           placeholder="090-1234-5678">

    <label for="email">メールアドレス（確認メールをお送りします）</label>
    <input type="email" id="email" name="email" value="{{ old('email', $defaults['email'] ?? '') }}" maxlength="100">

    <label for="request_note">ご要望（任意）</label>
    <textarea id="request_note" name="request_note" rows="3" maxlength="500">{{ old('request_note') }}</textarea>

    <p class="disclaimer">※ 自主制作デモのため、実際のサービス提供は行われません。個人情報は入力しないでください（電話番号は架空の番号で構いません）。</p>
    <button class="btn" type="submit">この内容で予約する</button>
  </form>
</div>
@endsection
