@extends('layouts.guest', ['title' => 'Cannot connect'])

@section('content')
<div>
    <h1 class="title" style="font-size:22px">Cannot connect</h1>
    <div class="err" style="margin-top:8px">{{ $message }}</div>
</div>
<a class="btn2" href="{{ route('projects.index') }}">Back to Graphix SEO</a>
@endsection
