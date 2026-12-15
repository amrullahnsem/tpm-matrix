@extends('layouts.app')
@section('title', 'Required levels · '.$position->title)

@section('content')
@use('App\Support\Icons')
@if ($message)<div class="alert success"><span>{{ icon('check', 16) }} {{ $message }}</span></div>@endif
@if ($error)<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>@endif

<section class="hero" style="padding:20px 24px;">
  <span class="eyebrow">{{ icon('target', 14) }} Plant Setup &middot; Job position</span>
  <h1 style="font-size:28px;">{{ $position->title }}</h1>
  <p>{{ $position->department ?: 'No department' }} &middot; Set the level this job requires for each skill.</p>
</section>

<div class="toolbar">
  <a class="btn sec" href="{{ url('/admin') }}?tab=positions">&larr; Back to job positions</a>
  <div class="btn-row" style="align-items:center;">
    <span style="color:var(--muted); font-size:13px;">Set every skill to</span>
    @foreach ($ratingScale as $r)<button type="button" class="btn sec sm" onclick="setAll('{{ $r->value }}')">{{ $r->value }}</button>@endforeach
    <button type="button" class="btn sec sm" onclick="setAll('')">Not required</button>
  </div>
</div>

<form method="post" action="{{ url('/admin/positions/'.$position->id.'/requirements') }}" id="req-form">
  @csrf
  <div class="card flush">
    @foreach ($categories as $category => $group)
    <div style="padding:10px 18px; background:var(--surface-3); border-bottom:1px solid var(--line); font-weight:700; font-size:12px; letter-spacing:.7px; text-transform:uppercase; color:var(--ink-2);">
      {{ $category }}
    </div>
    @foreach ($group as $c)
    @php $current = $requirements[$c->id] ?? null; @endphp
    <div class="rate-row">
      <div>
        <div class="name">{{ $c->name }}</div>
        @if ($c->description)<div style="color:var(--muted); font-size:12.5px;">{{ $c->description }}</div>@endif
      </div>
      <div class="rate" role="radiogroup" aria-label="Required level for {{ $c->name }}">
        @foreach ($ratingScale as $r)
        <label title="{{ $r->value }} = {{ $r->label }} ({{ $r->percentage }}%)">
          <input type="radio" name="req_{{ $c->id }}" value="{{ $r->value }}" @checked($current !== null && (int) $current === $r->value)>
          <span><b>{{ $r->value }}</b><small>{{ Icons::SHORT_RATING[$r->value] }}</small></span>
        </label>
        @endforeach
        <label class="skip" title="This skill does not apply to this job">
          <input type="radio" name="req_{{ $c->id }}" value="" @checked($current === null)>
          <span><small style="margin:0;">Not required</small></span>
        </label>
      </div>
    </div>
    @endforeach
    @endforeach
  </div>
</form>

<div class="live">
  <div>
    <div class="big" id="req-count">0</div>
    <div class="sub">Skills required for this job</div>
  </div>
  <div style="margin-left:auto; display:flex; gap:10px; align-items:center;">
    <a class="btn sec" href="{{ url('/admin') }}?tab=positions">Cancel</a>
    <button class="btn" type="submit" form="req-form">{{ icon('check', 15) }} Save required levels</button>
  </div>
</div>
@endsection

@push('scripts')
<script>
function countRequired() {
  const picked = document.querySelectorAll('#req-form .rate input:checked');
  document.getElementById('req-count').textContent = [...picked].filter(i => i.value !== '').length;
}
function setAll(value) {
  document.querySelectorAll('#req-form .rate').forEach(group => {
    const input = [...group.querySelectorAll('input')].find(i => i.value === value);
    if (input) input.checked = true;
  });
  countRequired();
}
document.getElementById('req-form').addEventListener('change', countRequired);
countRequired();
</script>
@endpush
