<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>@yield('title', '管理') | BARBER KAKU 管理画面（デモ）</title>
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
<header class="site-header">
  <div class="inner">
    <a class="brand" href="{{ route('admin.dashboard') }}">BARBER KAKU 管理</a>
    <span class="badge">自主制作デモ</span>
    <nav>
      <a href="{{ route('admin.dashboard') }}" class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">ダッシュボード</a>
      <a href="{{ route('admin.reservations') }}" class="{{ request()->routeIs('admin.reservations*') ? 'active' : '' }}">予約一覧</a>
      <a href="{{ route('admin.customers') }}" class="{{ request()->routeIs('admin.customers*') ? 'active' : '' }}">顧客カルテ</a>
      <a href="{{ route('admin.line') }}" class="{{ request()->routeIs('admin.line*') ? 'active' : '' }}">LINE会話 @if ($lineWaitingCount)<span class="nav-count">{{ $lineWaitingCount }}</span>@endif</a>
      <a href="{{ route('admin.mail_logs') }}" class="{{ request()->routeIs('admin.mail_logs') ? 'active' : '' }}">送信メール</a>
    </nav>
    <form method="POST" action="{{ route('logout') }}">
      @csrf
      <button class="btn small secondary" type="submit">ログアウト</button>
    </form>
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
  <p class="footer">自主制作ポートフォリオデモ / データはすべて架空です</p>
</div>
</body>
</html>
