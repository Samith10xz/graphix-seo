{{-- Team notes of one step. Needs $project, $step, $canManage; optional $rows (textarea height). --}}
<section class="card" style="flex:3 1 480px">
    <p class="ct">Team notes</p>
    <div class="muted small">Write up the work for this step here. It is saved with the project and shown in its report.</div>
    @if ($canManage && ! $step->isApproved())
        <form method="post" action="{{ route('plan.notes', [$project, $step->key]) }}" style="display:flex;flex-direction:column;gap:10px;margin-top:12px">
            @csrf
            <label for="notes" class="sr">Notes for {{ $step->name }}</label>
            <textarea id="notes" name="notes" class="in" rows="{{ $noteRows ?? 14 }}">{{ old('notes', $step->notes) }}</textarea>
            <div><button class="btn2" type="submit">Save notes</button></div>
        </form>
    @else
        <div style="white-space:pre-wrap;margin-top:12px;font-size:14px;line-height:1.6">{{ $step->notes ?: 'No notes yet.' }}</div>
    @endif
</section>
