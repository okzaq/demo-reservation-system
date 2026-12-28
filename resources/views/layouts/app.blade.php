<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>@yield('title', '予約') | BARBER KAKU（架空店舗デモ）</title>
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
<header class="site-header">
  <div class="inner">
    <a class="brand" href="{{ route('booking.index') }}">BARBER KAKU</a>
    <span class="badge">自主制作デモ（架空店舗）</span>
    <nav>
      @if ($lineSessionUser)
        <a href="{{ route('booking.index') }}" class="{{ request()->routeIs('booking.*') ? 'active' : '' }}">予約する</a>
        <a href="{{ route('line.reservations') }}" class="{{ request()->routeIs('line.reservations') ? 'active' : '' }}">予約の確認・キャンセル</a>
      @else
        <a href="{{ route('booking.index') }}">Web予約</a>
        <a href="{{ route('login') }}">管理画面</a>
      @endif
    </nav>
  </div>
</header>
<div class="wrap">
  @if ($lineSessionUser)
    <div class="line-bar">
      <span>{{ $lineSessionUser->label() }} さんとしてLINEと連携中</span>
      <form method="POST" action="{{ route('liff.logout') }}">@csrf<button class="link" type="submit">連携を終了</button></form>
    </div>
  @endif
  @if (session('error'))
    <div class="flash error">{{ session('error') }}</div>
  @endif
  @if (session('success'))
    <div class="flash success">{{ session('success') }}</div>
  @endif
  @yield('content')
  <p class="footer">
    本サイトは自主制作のポートフォリオデモです。実在の店舗ではなく、予約は実際のサービス提供を伴いません。<br>
    制作: <a href="https://github.com/okzaq" target="_blank" rel="noopener">OKZAQ</a>（Laravel / MySQL）
  </p>
</div>
</body>
</html>
