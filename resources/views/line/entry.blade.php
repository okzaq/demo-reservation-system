@extends('layouts.app')
@section('title', 'LINEで予約')
@section('content')
<div class="card complete-box" id="liff-entry">
  @if ($liffId)
    @if (session('error'))
      <p>もう一度お試しいただくか、LINEを使わずにご予約ください。</p>
      <p><a class="btn line" href="{{ \App\Services\Line\Liff::url($to) }}">LINEで開き直す</a></p>
    @else
      <p id="liff-status">LINEで本人確認をしています…</p>
      <p id="liff-retry" hidden><a class="btn line" href="{{ \App\Services\Line\Liff::url($to) }}">LINEで開き直す</a></p>
      <noscript><p>この画面には JavaScript が必要です。</p></noscript>
      <form id="liff-form" method="POST" action="{{ route('liff.login') }}">
        @csrf
        <input type="hidden" name="id_token">
        <input type="hidden" name="to" value="{{ $to }}">
      </form>
    @endif
  @elseif ($devLogin)
    <h1>LINEからの予約を試す（ローカル用）</h1>
    <p class="disclaimer">LINE_LIFF_ID が未設定のため、架空の友だち「デモ 太郎」として開きます。LINE には接続しません。</p>
    <form method="POST" action="{{ route('liff.dev_login') }}">
      @csrf
      <input type="hidden" name="to" value="{{ $to }}">
      <button class="btn" type="submit">デモ 太郎 として開く</button>
    </form>
  @else
    <p>LINEからの予約は、ただいま準備中です。</p>
  @endif
  <p><a href="{{ route('booking.index') }}">LINEを使わずに予約する</a></p>
</div>

@if ($liffId && ! session('error'))
<script src="https://static.line-scdn.net/liff/edge/2/sdk.js"></script>
<script>
(async () => {
  const fail = (message) => {
    document.getElementById('liff-status').textContent = message;
    document.getElementById('liff-retry').hidden = false;
  };
  if (typeof liff === 'undefined') {
    return fail('LINEに接続できませんでした。通信の状態を確かめて、もう一度お試しください。');
  }

  // 1回目の表示では、行き先が liff.state の中に入って届く。初期化で書き換わる前に読んでおく
  const params = new URLSearchParams(location.search);
  const state = params.get('liff.state');
  const to = params.get('to') || (state && new URLSearchParams(state.slice(state.indexOf('?') + 1)).get('to'));

  try {
    // 終わるまで画面を移動しない（LINEから受け取った情報が失われるため）
    await liff.init({ liffId: @json($liffId), withLoginOnExternalBrowser: true });

    // IDトークンの期限は1時間。古いものが残っていたら、取り直す
    const decoded = liff.getDecodedIDToken();
    if (decoded && decoded.exp * 1000 < Date.now() + 30000) {
      liff.logout();
      if (!liff.isInClient()) {
        return liff.login({ redirectUri: @json(route('liff.entry')) + '?to=' + (to || 'booking') });
      }
      return fail('時間がたったため、確認の期限が切れました。もう一度開いてください。');
    }

    const token = liff.getIDToken();
    if (!token) {
      return fail('LINEでの確認に必要な許可がありません。もう一度開いて、許可してください。');
    }
    const form = document.getElementById('liff-form');
    form.elements.id_token.value = token;
    if (to) form.elements.to.value = to;
    form.submit();
  } catch (e) {
    console.error(e);
    fail('LINEでの確認に失敗しました。もう一度お試しください。');
  }
})();
</script>
@endif
@endsection
