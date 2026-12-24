@php $history = array_reverse($data['history'] ?? []); $asked = $handler->questions($project, $step); @endphp
<div class="row-wrap">
@if ($history)
<section class="card" style="flex:1 1 260px">
    <p class="ct">Named in AI answers</p>
    @foreach (array_slice($history, 0, 6) as $h)
        <div class="kv"><span>{{ \Illuminate\Support\Carbon::parse($h['date'])->format('j M Y') }}</span><span><strong>{{ $h['named'] }}</strong> of {{ $h['answers'] }} answers</span></div>
    @endforeach
</section>
@endif
<section class="card" style="flex:2 1 360px">
    <p class="ct">Questions to ask</p>
    @if ($canEdit)
    <form method="post" action="{{ route('plan.questions', $project) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:8px">
        @csrf
        <label for="questions" class="sr">Questions, one per line</label>
        <textarea id="questions" name="questions" class="in" rows="5">{{ old('questions', implode("\n", $asked)) }}</textarea>
        <div class="hint" style="margin-top:0">One per line, up to {{ $handler::MAX_QUESTIONS }}, the way a customer would ask. Do not name the business. Every refresh costs a little credit.</div>
        <div><button class="btn2" type="submit">Save questions</button></div>
    </form>
    @else
    <ul style="margin:8px 0 0;padding-left:20px;line-height:1.7">@forelse ($asked as $q)<li>{{ $q }}</li>@empty<li>None yet.</li>@endforelse</ul>
    @endif
</section>
</div>
