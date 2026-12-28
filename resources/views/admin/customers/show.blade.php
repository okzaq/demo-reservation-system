@extends('layouts.admin')
@section('title', $customer->name . ' 様のカルテ')
@section('content')
<h1>{{ $customer->name }} 様のカルテ</h1>

<div class="card">
  <dl class="detail">
    <dt>フリガナ</dt><dd>{{ $customer->kana ?: '—' }}</dd>
    <dt>電話番号</dt><dd>{{ $customer->phone }}</dd>
    <dt>メール</dt><dd>{{ $customer->email ?: '—' }}</dd>
    <dt>LINE</dt>
    <dd>
      @forelse ($customer->lineUsers as $lineUser)
        <a href="{{ route('admin.line.show', $lineUser) }}">{{ $lineUser->label() }}</a>（{{ $lineUser->friendLabel() }}）
      @empty
        —
      @endforelse
    </dd>
    <dt>初回登録</dt><dd>{{ $customer->created_at->isoFormat('YYYY年M月D日') }}</dd>
  </dl>
</div>

<div class="card">
  <h2>カルテメモ</h2>
  @if ($errors->any())
    <ul class="errors">
      @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
    </ul>
  @endif
  <form class="stack" method="POST" action="{{ route('admin.customers.note', $customer) }}">
    @csrf
    @method('PATCH')
    <textarea name="note" rows="4" maxlength="2000"
              placeholder="施術の好み・注意事項などを記録">{{ old('note', $customer->note) }}</textarea>
    <br>
    <button class="btn small" type="submit">メモを保存</button>
  </form>
</div>

<div class="card">
  <h2>来店・予約履歴（{{ $history->count() }}件）</h2>
  <div class="table-scroll">
    <table>
      <thead><tr><th>日時</th><th>メニュー</th><th>状態</th><th>予約番号</th></tr></thead>
      <tbody>
        @forelse ($history as $r)
          <tr>
            <td>{{ $r->date->isoFormat('YYYY/M/D(ddd)') }} {{ $r->starts_at }}</td>
            <td>{{ $r->service->name }}</td>
            <td><span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span></td>
            <td>{{ $r->code }}</td>
          </tr>
        @empty
          <tr><td colspan="4">履歴がありません</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</div>

<a href="{{ route('admin.customers') }}">← 顧客一覧へ戻る</a>
@endsection
