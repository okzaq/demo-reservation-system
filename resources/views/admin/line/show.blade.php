@extends('layouts.admin')
@section('title', $user->label() . ' さんとのLINE')
@section('content')
<h1>{{ $user->label() }} さんとのLINE</h1>

<div class="card">
  <dl class="detail">
    <dt>状態</dt>
    <dd>
      @if ($user->isBlocked())
        <span class="chip cancelled">ブロック中</span>（{{ $user->unfollowed_at?->isoFormat('M/D HH:mm') }}〜）
      @else
        <span class="chip {{ $user->canReceive() ? 'confirmed' : 'cancelled' }}">{{ $user->friendLabel() }}</span>
      @endif
    </dd>
    <dt>応答モード</dt>
    <dd>
      @if ($user->ai_enabled)
        <span class="chip confirmed">AI応答</span>
      @else
        <span class="chip human">有人対応</span>
        @if ($user->handoff_reason)<span class="disclaimer">（{{ $user->handoff_reason }}）</span>@endif
      @endif
      <form class="inline" method="POST" action="{{ route('admin.line.mode', $user) }}">
        @csrf
        @method('PATCH')
        <input type="hidden" name="ai_enabled" value="{{ $user->ai_enabled ? 0 : 1 }}">
        <button class="btn small secondary" type="submit">{{ $user->ai_enabled ? '有人対応に切り替える' : 'AI応答に戻す' }}</button>
      </form>
    </dd>
    <dt>本日のAI応答</dt><dd>{{ $aiToday }} / {{ $aiLimit }} 回</dd>
    <dt>顧客カルテ</dt>
    <dd>
      @if ($user->customer)
        <a href="{{ route('admin.customers.show', $user->customer) }}">{{ $user->customer->name }} 様</a>
        <span class="disclaimer">（予約で入力した電話番号で結びつけています）</span>
      @else
        —
      @endif
    </dd>
    {{-- 公開デモの管理画面なので、userId は末尾だけ出す --}}
    <dt>LINE userId</dt><dd><code>…{{ substr($user->line_user_id, -6) }}</code></dd>
  </dl>
</div>

@if ($reservations->isNotEmpty())
  <div class="card">
    <h2>LINEから取った予約</h2>
    <div class="table-scroll">
      <table>
        <thead><tr><th>日時</th><th>メニュー</th><th>状態</th><th>予約番号</th><th>LINEでのお知らせ</th></tr></thead>
        <tbody>
          @foreach ($reservations as $r)
            <tr>
              <td>{{ $r->dateTimeLabel() }}</td>
              <td>{{ $r->service->name }}</td>
              <td><span class="chip {{ $r->status }}">{{ $r->statusLabel() }}</span></td>
              <td>{{ $r->code }}</td>
              <td class="preview">
                @forelse ($r->notices as $notice)<div>{{ $notice->label() }}</div>@empty — @endforelse
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  </div>
@endif

<div class="card">
  <h2>会話</h2>
  <div class="chat">
    @forelse ($messages as $m)
      <div class="bubble-row {{ $m->direction }} {{ $m->sender }}">
        <div class="bubble">{{ $m->text }}</div>
        <div class="bubble-meta">
          {{ $m->senderLabel() }} ・ {{ $m->created_at->isoFormat('M/D HH:mm') }}
          @if ($m->delivery) ・ {{ $m->delivery === 'reply' ? 'Reply' : 'Push' }} @endif
          @if ($m->status && $m->status !== 'sent') ・ <span class="{{ $m->status }}">{{ $m->statusLabel() }}</span> @endif
          @if (! empty($m->meta['tools'])) ・ 道具: {{ implode(', ', $m->meta['tools']) }} @endif
          @if (($m->meta['engine'] ?? '') === 'mock') ・ モック @endif
        </div>
      </div>
    @empty
      <p class="disclaimer">メッセージはありません</p>
    @endforelse
  </div>
</div>

<div class="card">
  <h2>スタッフから返信</h2>
  @if ($errors->any())
    <ul class="errors">
      @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
    </ul>
  @endif
  @if (! $user->canReceive())
    <p class="disclaimer">{{ $user->friendLabel() }}のため送信できません。</p>
  @else
    <p class="disclaimer">
      お客様のメッセージから{{ \App\Services\Line\StaffReplySender::REPLY_TOKEN_TTL_SECONDS }}秒以内（有人対応中）なら無料の返信（Reply）で、それ以外は Push で送ります。
      Push は、きょうはあと {{ $staffRemaining }} 通まで送れます。返信するとこの会話は有人対応に切り替わります。
    </p>
    <form class="stack" method="POST" action="{{ route('admin.line.reply', $user) }}">
      @csrf
      <textarea name="text" rows="3" maxlength="2000" placeholder="お客様への返信">{{ old('text') }}</textarea>
      <br>
      <button class="btn small" type="submit">送信する</button>
    </form>
  @endif
</div>

<a href="{{ route('admin.line') }}">← LINE会話の一覧へ戻る</a>
<script>
  // 最新のメッセージが見えるよう、会話欄を一番下までスクロールしておく
  document.querySelectorAll('.chat').forEach(el => { el.scrollTop = el.scrollHeight; });
</script>
@endsection
