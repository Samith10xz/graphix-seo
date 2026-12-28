{{-- <option>s for a country picker: common markets first, then every country A–Z. Pass $selected. --}}
@php $all = array_map(fn ($c) => $c[0], \App\Support\Markets::LIST); @endphp
<optgroup label="Common markets">
    @foreach (\App\Support\Markets::COMMON as $code)
        <option value="{{ $code }}" @selected(($selected ?? '') === $code)>{{ $all[$code] }}</option>
    @endforeach
</optgroup>
<optgroup label="All countries">
    @foreach ($all as $code => $name)
        @unless (in_array($code, \App\Support\Markets::COMMON, true))
            <option value="{{ $code }}" @selected(($selected ?? '') === $code)>{{ $name }}</option>
        @endunless
    @endforeach
</optgroup>
