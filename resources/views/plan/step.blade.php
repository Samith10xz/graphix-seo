@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Finish and approve the earlier steps first.</div></section>
@else
<div class="row-wrap">
<section class="card" style="flex:3 1 480px">
    <p class="ct">Team notes</p>
    <div class="muted small">Write up the work for this step here. It is saved with the project and shown in its report.</div>
    @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:12px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="14">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;margin-top:12px;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes yet.' }}</div>
    @endif
</section>
<aside class="card" style="flex:2 1 260px">
    <p class="ct">About this step</p>
    <div class="muted small" style="line-height:1.6">
        This step will be filled in automatically in a later update. Until then, the team writes the work in the notes and approves it here.
        @if ($sheet)<br><br>It replaces the <strong>{{ $sheet }}</strong> tab of the SEO plan sheet.@endif
    </div>
</aside>
</div>
@endif
@endsection
