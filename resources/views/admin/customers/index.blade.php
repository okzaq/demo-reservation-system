@extends('layouts.admin')
@section('title', '顧客カルテ')
@section('content')
<h1>顧客カルテ</h1>

<form class="filter-bar" method="GET" action="{{ route('admin.customers') }}">
  <input type="text" name="q" value="{{ $keyword }}" placeholder="名前・カナ・電話番号で検索" style="min-width:240px">
  <button class="btn small" type="submit">検索</button>
  <a class="btn small secondary" href="{{ route('admin.customers') }}">クリア</a>
</form>

<div class="table-scroll">
  <table>
    <thead><tr><th>お名前</th><th>フリガナ</th><th>電話番号</th><th>来店回数</th><th></th></tr></thead>
    <tbody>
      @forelse ($customers as $customer)
        <tr>
          <td>{{ $customer->name }}</td>
          <td>{{ $customer->kana }}</td>
          <td>{{ $customer->phone }}</td>
          <td>{{ $customer->reservations_count }}回</td>
          <td><a class="btn small secondary" href="{{ route('admin.customers.show', $customer) }}">カルテを開く</a></td>
        </tr>
      @empty
        <tr><td colspan="5">該当する顧客がいません</td></tr>
      @endforelse
    </tbody>
  </table>
</div>

{{ $customers->links() }}
@endsection
