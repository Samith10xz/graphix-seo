{{-- Numbered pager: $p is a LengthAwarePaginator; shows first, last and two pages either side of the current one. --}}
@if ($p->lastPage() > 1)
@php
    $cur = $p->currentPage(); $last = $p->lastPage();
    $nums = collect([1, $last])->merge(range(max(1, $cur - 2), min($last, $cur + 2)))->unique()->sort()->values();
@endphp
<nav class="pager" aria-label="{{ $label ?? 'Pages' }}">
    <span>Showing {{ number_format($p->firstItem()) }}–{{ number_format($p->lastItem()) }} of {{ number_format($p->total()) }}</span>
    <span style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
        @if ($cur > 1)<a href="{{ $p->url($cur - 1) }}" aria-label="Previous page">‹ Prev</a>@else<span class="off">‹ Prev</span>@endif
        @foreach ($nums as $i => $n)
            @if ($i > 0 && $n - $nums[$i - 1] > 1)<span aria-hidden="true">…</span>@endif
            @if ($n === $cur)<span aria-current="page" style="padding:6px 10px;border-radius:8px;background:var(--ink);color:#fff;font-weight:600">{{ $n }}</span>
            @else<a href="{{ $p->url($n) }}">{{ $n }}</a>@endif
        @endforeach
        @if ($cur < $last)<a href="{{ $p->url($cur + 1) }}" aria-label="Next page">Next ›</a>@else<span class="off">Next ›</span>@endif
    </span>
</nav>
@endif
