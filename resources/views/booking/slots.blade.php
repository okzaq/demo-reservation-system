@extends('layouts.app')
@section('title', '空き枠の選択')
@section('content')
<h1>空き枠の選択</h1>
<div class="card">
  <strong>{{ $service->name }}</strong>（所要 {{ $service->duration_minutes }}分 / ¥{{ number_format($service->price) }}）
  <a href="{{ route('booking.index') }}" style="font-size:.84rem;margin-left:10px">メニューを選び直す</a>
</div>

<div class="week-nav">
  <span>
    @if ($week > 0)
      <a class="btn small secondary" href="{{ route('booking.slots', [$service, 'week' => $week - 1]) }}">← 前の週</a>
    @endif
  </span>
  <span>
    @if ($week < 3)
      <a class="btn small secondary" href="{{ route('booking.slots', [$service, 'week' => $week + 1]) }}">次の週 →</a>
    @endif
  </span>
</div>

<div class="table-scroll">
  <table class="slot-grid">
    <thead>
      <tr>
        @foreach ($calendar as $date => $slots)
          @php($day = \Carbon\CarbonImmutable::parse($date))
          <th class="{{ $day->isToday() ? 'today' : '' }}">
            {{ $day->isoFormat('M/D') }}<br>{{ $day->isoFormat('(ddd)') }}
          </th>
        @endforeach
      </tr>
    </thead>
    <tbody>
      @php($maxRows = collect($calendar)->map(fn ($s) => count($s))->max() ?: 1)
      @for ($row = 0; $row < $maxRows; $row++)
        <tr>
          @foreach ($calendar as $date => $slots)
            @php($slot = $slots[$row] ?? null)
            <td>
              @if ($slot === null)
                <span class="na">{{ empty($slots) && $row === 0 ? '定休日' : '' }}</span>
              @elseif ($slot['available'])
                <a class="slot" href="{{ route('booking.form', [$service, 'date' => $date, 'time' => $slot['time']]) }}">{{ $slot['time'] }}</a>
              @else
                <span class="na">✕</span>
              @endif
            </td>
          @endforeach
        </tr>
      @endfor
    </tbody>
  </table>
</div>
<p class="disclaimer">時刻をクリックすると予約フォームに進みます。「✕」は予約済みまたは受付終了の枠です。</p>
@endsection
