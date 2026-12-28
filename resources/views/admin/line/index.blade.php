@extends('layouts.admin')
@section('title', 'LINE会話')
@section('content')
<h1>LINE会話</h1>
<p class="disclaimer">
  公式LINE「BARBER KAKU（デモ）」に届いたメッセージと、AI・スタッフの返信の記録です。
  AI: {{ $aiEngine }} ／ LINE: {{ $connected ? '接続済み' : '未接続（送信はログのみ）' }}
  @if (config('line.add_friend_url'))
    ／ <a href="{{ config('line.add_friend_url') }}" target="_blank" rel="noopener">友だち追加URL</a>
  @endif
</p>

<div class="stats">
  @foreach ($stats as $label => $num)
    <div class="stat"><div class="num">{{ $num }}</div><div class="label">{{ $label }}</div></div>
  @endforeach
</div>

<div class="filter-bar">
  @foreach ($filters as $key => $label)
    <a class="btn small {{ $filter === $key ? '' : 'secondary' }}" href="{{ route('admin.line', $key ? ['filter' => $key] : []) }}">{{ $label }}</a>
  @endforeach
</div>

<div class="table-scroll">
  <table>
    <thead><tr><th>お客様</th><th>状態</th><th>最新のメッセージ</th><th>日時</th></tr></thead>
    <tbody>
      @forelse ($users as $u)
        <tr>
          <td><a href="{{ route('admin.line.show', $u) }}">{{ $u->label() }}</a></td>
          <td>
            @if ($u->isBlocked())
              <span class="chip cancelled">ブロック</span>
            @elseif (! $u->canReceive())
              <span class="chip cancelled">{{ $u->friendLabel() }}</span>
            @elseif ($u->isWaitingForStaff())
              <span class="chip waiting">対応待ち</span>
            @elseif (! $u->ai_enabled)
              <span class="chip human">有人対応</span>
            @else
              <span class="chip confirmed">AI応答</span>
            @endif
          </td>
          <td class="preview">
            @if ($u->latestMessage)
              <span class="who">{{ $u->latestMessage->senderLabel() }}：</span>{{ \Illuminate\Support\Str::limit($u->latestMessage->text, 60) }}
            @endif
          </td>
          <td style="white-space:nowrap">{{ $u->last_message_at?->isoFormat('M/D(ddd) HH:mm') }}</td>
        </tr>
      @empty
        <tr><td colspan="4">会話はまだありません。ローカルでは <code>php artisan line:simulate "明日の午後空いてる？"</code> で試せます。</td></tr>
      @endforelse
    </tbody>
  </table>
</div>

{{ $users->links() }}
@endsection
