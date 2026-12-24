@extends('layouts.app', ['title' => $step->name.' · '.$project->domain])

@section('content')
@include('partials.project-header', ['section' => 'SEO Plan'])
@include('plan._rail')

@if ($step->status === 'locked')
    <section class="card"><div class="empty">This step is locked. Finish and approve the earlier steps first.</div></section>
@else
<div class="row-wrap">
@include('plan._notes')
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
