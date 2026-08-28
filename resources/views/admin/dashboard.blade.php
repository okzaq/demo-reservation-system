@extends('layouts.admin')
@section('title', 'ダッシュボード')
@section('content')
<h1>ダッシュボード</h1>
<div class="stats">
  @foreach ($stats as $label => $num)
    <div class="stat"><div class="num">{{ $num }}</div><div class="label">{{ $label }}</div></div>
  @endforeach
</div>

<div class="card">
  <h2>本日の予約</h2>
  @if ($todayReservations->isEmpty())
    <p class="disclaimer">本日の予約はありません</p>
  @else
    <div class="table-scroll">
      <table>
        <thead><tr><th>時間</th><th>お客様</th><th>メニュー</th><th>状態</th></tr></thead>
        <tbody>
          @foreach ($todayReservations as $r)
            <tr>
              <td>{{ $r->starts_at }}〜{{ $r->ends_at }}</td>
              <td><a href="{{ route('admin.customers.show', $r->customer) }}">{{ $r->customer->name }}</a></td>
              <td>{{ $r->service->name }}</td>
              <td><span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</div>
@endsection
