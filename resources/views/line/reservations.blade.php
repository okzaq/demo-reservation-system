@extends('layouts.app')
@section('title', '予約の確認・キャンセル')
@section('content')
<h1>予約の確認・キャンセル</h1>

@forelse ($upcoming as $r)
  <div class="card">
    <dl class="detail">
      <dt>日時</dt><dd><strong>{{ $r->dateTimeLabel() }}</strong></dd>
      <dt>メニュー</dt><dd>{{ $r->service->name }}（¥{{ number_format($r->service->price) }}）</dd>
      <dt>予約番号</dt><dd>{{ $r->code }}</dd>
      <dt>状態</dt><dd><span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span></dd>
    </dl>
    @if ($r->isCancellableOnline())
      <details class="cancel">
        <summary>この予約をキャンセルする</summary>
        <p>{{ $r->dateTimeLabel() }} のご予約をキャンセルします。元には戻せません。日時を変えたいときは、キャンセルしてから予約を取り直してください。</p>
        <form method="POST" action="{{ route('line.reservations.cancel', $r->code) }}">
          @csrf
          <button class="btn danger" type="submit">キャンセルを確定する</button>
        </form>
      </details>
    @else
      <p class="disclaimer">当日のキャンセルは、お電話でご連絡ください（デモのため、実際の電話番号はありません）。</p>
    @endif
  </div>
@empty
  <div class="card">
    <p>LINEから取った、これからのご予約はありません。</p>
    <a class="btn" href="{{ route('booking.index') }}">予約する</a>
  </div>
@endforelse

<div class="card">
  <details @if (old('code') || $errors->any()) open @endif>
    <summary>Webで取った予約をLINEに登録する</summary>
    <p class="disclaimer">登録すると、LINEからキャンセルでき、確定と前日のお知らせも届きます。</p>
    @if ($errors->any())
      <ul class="errors">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    @endif
    <form class="stack" method="POST" action="{{ route('line.reservations.attach') }}">
      @csrf
      <label class="required" for="code">予約番号</label>
      <input type="text" id="code" name="code" value="{{ old('code') }}" required maxlength="20" placeholder="RAB12CD3" autocapitalize="characters">
      <label class="required" for="phone_last4">予約時の電話番号の下4桁</label>
      <input type="text" id="phone_last4" name="phone_last4" value="{{ old('phone_last4') }}" required maxlength="10" inputmode="numeric" placeholder="1234">
      <p><button class="btn" type="submit">登録する</button></p>
    </form>
  </details>
</div>

@if ($past->isNotEmpty())
  <div class="card">
    <h2>これまでの予約</h2>
    @foreach ($past as $r)
      <p class="past">{{ $r->dateTimeLabel() }}　{{ $r->service->name }} <span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span></p>
    @endforeach
  </div>
@endif
@endsection
