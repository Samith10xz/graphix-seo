@php
    $approved = $step->rows()->where('state', 'approved')->get();
    $rules = \App\Modules\Plan\Handlers\RedirectionHandler::apacheRules($approved);
@endphp
@if ($rules['rules'] !== '')
<section class="card">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
        <div><p class="ct">Rules for the approved redirects</p><div class="muted small">For Apache or LiteSpeed servers such as Hostinger: paste at the top of the .htaccess file. On WordPress, a redirect plugin does the same job.</div></div>
        <button class="btn2 btn-sm copy" type="button" data-from="htaccess">Copy</button>
    </div>
    <pre class="code" id="htaccess">{{ $rules['rules'] }}</pre>
    @if ($rules['skipped'])<div class="muted small" style="margin-top:8px">{{ $rules['skipped'] }} address(es) with a "?" part or special characters are not in the rules. Add those by hand.</div>@endif
</section>
@endif
