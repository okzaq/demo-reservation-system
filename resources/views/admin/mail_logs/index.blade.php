@extends('layouts.admin')
@section('title', '送信メールログ')
@section('content')
<h1>送信メールログ</h1>
<p class="disclaimer">
  デモのため実際のメール送信は行わず、送信内容をここに記録しています（実案件では Mailable + キュー送信に置き換える部分です）。
</p>

@forelse ($logs as $log)
  <div class="card">
    <dl class="detail">
      <dt>日時</dt><dd>{{ $log->created_at->isoFormat('YYYY/M/D(ddd) HH:mm') }}</dd>
      <dt>宛先</dt><dd>{{ $log->to }}</dd>
      <dt>件名</dt><dd>{{ $log->subject }}</dd>
    </dl>
    <details style="margin-top:8px">
      <summary style="font-size:.84rem;cursor:pointer">本文を表示</summary>
      <pre class="mail-body">{{ $log->body }}</pre>
    </details>
  </div>
@empty
  <p>送信ログはまだありません</p>
@endforelse

{{ $logs->links() }}
@endsection
