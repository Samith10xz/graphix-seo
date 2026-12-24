{{-- Needs $pages (a paginator) and $what (what is counted). --}}
@if ($pages->hasPages())
<div class="pager">
    <span>Showing {{ number_format($pages->firstItem() ?? 0) }}–{{ number_format($pages->lastItem() ?? 0) }} of {{ number_format($pages->total()) }} {{ $what }}</span>
    <span style="display:flex;gap:8px;align-items:center">
        @if ($pages->onFirstPage())<span class="off">Previous</span>@else<a href="{{ $pages->previousPageUrl() }}">Previous</a>@endif
        <span>Page {{ $pages->currentPage() }} of {{ $pages->lastPage() }}</span>
        @if ($pages->hasMorePages())<a href="{{ $pages->nextPageUrl() }}">Next</a>@else<span class="off">Next</span>@endif
    </span>
</div>
@endif
