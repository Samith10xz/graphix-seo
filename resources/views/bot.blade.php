@extends('layouts.guest', ['title' => 'About GraphixSEOBot'])

@section('content')
<div>
    <h1 class="title" style="font-size:22px">About GraphixSEOBot</h1>
    <div class="muted small" style="margin-top:4px">The crawler of Graphix SEO, a website audit tool.</div>
</div>
<div class="small" style="display:flex;flex-direction:column;gap:12px;line-height:1.6">
    <div>If you found this name in your server logs, someone ran an SEO audit that includes your website. The bot reads public pages the way a search engine does. It does not sign in, send forms or change anything.</div>
    <div>It identifies itself as:<br><span class="mono" style="overflow-wrap:anywhere">{{ config('crawler.user_agent') }}</span></div>
    <div>It pauses between requests and slows down when a server answers 429 or 503. It follows robots.txt by default. To keep it out, add this to your robots.txt:</div>
    <pre class="mono" style="margin:0;padding:12px;background:#F1F5F9;border-radius:8px">User-agent: GraphixSEOBot
Disallow: /</pre>
</div>
@endsection
