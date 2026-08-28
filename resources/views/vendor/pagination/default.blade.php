@if ($paginator->hasPages())
  <nav class="pagination">
    @if ($paginator->onFirstPage())
      <span class="disabled">前へ</span>
    @else
      <a href="{{ $paginator->previousPageUrl() }}">前へ</a>
    @endif

    @foreach ($elements as $element)
      @if (is_string($element))
        <span class="disabled">{{ $element }}</span>
      @endif
      @if (is_array($element))
        @foreach ($element as $page => $url)
          @if ($page == $paginator->currentPage())
            <span class="active">{{ $page }}</span>
          @else
            <a href="{{ $url }}">{{ $page }}</a>
          @endif
        @endforeach
      @endif
    @endforeach

    @if ($paginator->hasMorePages())
      <a href="{{ $paginator->nextPageUrl() }}">次へ</a>
    @else
      <span class="disabled">次へ</span>
    @endif
  </nav>
@endif
