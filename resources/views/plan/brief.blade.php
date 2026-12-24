@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])
@use('App\Modules\Plan\Support\ClientBrief')

@if ($step->status === 'generating')
    @push('scripts')<script>setTimeout(() => location.reload(), 8000)</script>@endpush
@endif

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@php $canEdit = $canManage && in_array($step->status, ['ready', 'review'], true); @endphp
@if (! empty($step->data['notice']) && $step->status !== 'generating')
    <div class="alert info" role="status">{{ $step->data['notice'] }}</div>
@endif

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked.</div></section>
@else
<div class="row-wrap">
<section class="card" style="flex:3 1 480px">
    @if ($canEdit)
    <form method="post" action="{{ route('plan.brief', $project) }}" class="grid" style="gap:18px">
        @csrf
        @foreach (ClientBrief::FIELDS as $field => [$label, $hint, $long])
            <div class="field">
                <label for="{{ $field }}">{{ $label }}@if (in_array($field, ClientBrief::REQUIRED, true)) <span class="muted" style="font-weight:500">(needed)</span>@endif</label>
                @if ($long)
                    <textarea class="in" id="{{ $field }}" name="{{ $field }}" rows="3" style="min-height:84px" aria-describedby="{{ $field }}-hint">{{ old($field, $brief[$field] ?? '') }}</textarea>
                @else
                    <input class="in" id="{{ $field }}" name="{{ $field }}" value="{{ old($field, $brief[$field] ?? '') }}" aria-describedby="{{ $field }}-hint">
                @endif
                <div class="hint" id="{{ $field }}-hint">{{ $hint }}</div>
            </div>
        @endforeach
        <div><button class="btn" type="submit">Save brief</button></div>
    </form>
    @else
        @foreach (ClientBrief::FIELDS as $field => [$label])
            <div class="kv"><span class="muted">{{ $label }}</span><span style="white-space:pre-line">{{ ($brief[$field] ?? '') !== '' ? $brief[$field] : '—' }}</span></div>
        @endforeach
    @endif
</section>
<aside style="flex:2 1 260px;display:flex;flex-direction:column;gap:16px">
    @if ($canEdit)
    <section class="card">
        <p class="ct">Fill it from the website</p>
        <div class="muted small" style="line-height:1.6">AI reads the crawled pages and fills in the empty fields. It does not change what you typed. Save your own text first.</div>
        <form method="post" action="{{ route('plan.brief.suggest', $project) }}" style="margin-top:12px">@csrf<button class="btn2" type="submit" @disabled(! $crawled)>Suggest from website</button></form>
        @unless ($crawled)<div class="hint">Available after the first crawl.</div>@endunless
    </section>
    @endif
    <section class="card">
        <p class="ct">Where it is used</p>
        <div class="muted small" style="line-height:1.6">Schema Markup takes the name, phone, address, areas and links. Local SEO checks them on the site. AI Search Visibility turns services and areas into questions.</div>
    </section>
</aside>
</div>
<div class="row-wrap">@include('plan._notes', ['noteRows' => 5])</div>
@endif
@endsection
