@extends('layouts.app')
@section('title', '管理ログイン')
@section('content')
<h1>管理画面ログイン</h1>
@if ($errors->any())
  <ul class="errors">
    @foreach ($errors->all() as $error)
      <li>{{ $error }}</li>
    @endforeach
  </ul>
@endif
<div class="card" style="max-width:420px">
  <form class="stack" method="POST" action="{{ route('login.attempt') }}">
    @csrf
    <label class="required" for="email">メールアドレス</label>
    <input type="email" id="email" name="email" value="{{ old('email') }}" required>
    <label class="required" for="password">パスワード</label>
    <input type="password" id="password" name="password" required>
    <br>
    <button class="btn" type="submit">ログイン</button>
  </form>
</div>
<div class="card" style="max-width:420px">
  <strong>デモ用アカウント</strong>
  <p class="disclaimer" style="margin:6px 0 0">
    メール: <code>admin@example.com</code><br>
    パスワード: <code>demo-password</code><br>
    ※ 閲覧用に公開しているデモアカウントです
  </p>
</div>
@endsection
