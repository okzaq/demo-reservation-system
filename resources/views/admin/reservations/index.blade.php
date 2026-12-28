@extends('layouts.admin')
@section('title', '予約一覧')
@section('content')
<h1>予約一覧</h1>

<form class="filter-bar" method="GET" action="{{ route('admin.reservations') }}">
  <input type="date" name="date" value="{{ $filters['date'] ?? '' }}">
  <select name="status">
    <option value="">すべての状態</option>
    @foreach (\App\Models\Reservation::STATUSES as $value => $label)
      <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
    @endforeach
  </select>
  <button class="btn small" type="submit">絞り込み</button>
  <a class="btn small secondary" href="{{ route('admin.reservations') }}">クリア</a>
</form>

<div class="table-scroll">
  <table>
    <thead>
      <tr><th>予約番号</th><th>日時</th><th>お客様</th><th>メニュー</th><th>状態</th><th>LINE</th><th>操作</th></tr>
    </thead>
    <tbody>
      @forelse ($reservations as $r)
        <tr>
          <td>{{ $r->code }}</td>
          <td>{{ $r->date->isoFormat('M/D(ddd)') }} {{ $r->starts_at }}〜{{ $r->ends_at }}</td>
          <td><a href="{{ route('admin.customers.show', $r->customer) }}">{{ $r->customer->name }}</a></td>
          <td>{{ $r->service->name }}</td>
          <td>
            <span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span>
            @if ($r->cancelled_via)<div class="disclaimer">{{ $r->cancelled_via === 'line' ? 'お客様がLINEで' : 'お店で' }}</div>@endif
          </td>
          <td class="preview">
            @if ($r->line_user_id)
              <a href="{{ route('admin.line.show', $r->line_user_id) }}">LINEの会話</a>
              @foreach ($r->notices as $notice)<div class="disclaimer">{{ $notice->label() }}</div>@endforeach
            @else
              —
            @endif
          </td>
          <td>
            <form method="POST" action="{{ route('admin.reservations.status', $r) }}" style="display:flex;gap:6px">
              @csrf
              @method('PATCH')
              <select name="status">
                @foreach (\App\Models\Reservation::STATUSES as $value => $label)
                  <option value="{{ $value }}" @selected($r->status === $value)>{{ $label }}</option>
                @endforeach
              </select>
              <button class="btn small" type="submit">変更</button>
            </form>
          </td>
        </tr>
      @empty
        <tr><td colspan="7">該当する予約がありません</td></tr>
      @endforelse
    </tbody>
  </table>
</div>

{{ $reservations->links() }}
@endsection
