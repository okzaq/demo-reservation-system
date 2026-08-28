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
      <a href="{{ route('booking.index') }}">Web予約</a>
      <a href="{{ route('login') }}">管理画面</a>
    </nav>
  </div>
</header>
<div class="wrap">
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
