@extends('layouts.app')
@section('title', 'My Tasks · Hume Cement TPM Competency')

@section('hero')
@php $name = (tpm_user()['display_name'] ?? '') ?: (tpm_user()['username'] ?? ''); @endphp
<section class="hero">
  <span class="eyebrow">{{ icon('check', 14) }} My Tasks &middot; {{ $today->format('d M Y') }}</span>
  <h1>Welcome, {{ $name }}</h1>
  <p>
    @if ($counts['overdue'])<strong>{{ $counts['overdue'] }} overdue.</strong> Start with the red items at the top.
    @elseif ($counts['action'])You have <strong>{{ $counts['action'] }} thing{{ $counts['action'] != 1 ? 's' : '' }}</strong> waiting. The most urgent is at the top.
    @else Nothing is waiting for you right now.
    @endif
  </p>
  <div class="kpis">
    <div class="kpi {{ $counts['action'] ? 'hot' : '' }}"><div class="v">{{ $counts['action'] }}</div><div class="k">Waiting for you</div></div>
    <div class="kpi"><div class="v">{{ $counts['overdue'] }}</div><div class="k">Overdue {{ tip('The person was not assessed in the previous review cycle either.') }}</div></div>
    <div class="kpi"><div class="v">{{ $counts['soon'] }}</div><div class="k">Due soon {{ tip('Due within about a month, or needs attention now.') }}</div></div>
    @if ($progress['total'])
    <div class="kpi"><div class="v">{{ $progress['done'] }}<small>/{{ $progress['total'] }}</small></div><div class="k">Team assessed in {{ $cycle }}</div></div>
    @endif
  </div>
</section>
@endsection

@section('content')
@if ($progress['total'])
<div class="card cycle-bar">
  <strong>{{ $cycle }} review</strong>
  <div class="bar"><i class="{{ $progress['done'] == $progress['total'] ? 'high' : 'mid' }}" style="width:{{ (int) round(100 * $progress['done'] / $progress['total']) }}%"></i></div>
  <span><strong>{{ $progress['done'] }} of {{ $progress['total'] }}</strong> people assessed</span>
  <span style="color:var(--muted);">Cycle ends {{ $cycle_end->format('d M Y') }}
    {{ tip('Everyone is assessed once every quarter. The bar fills as you save an assessment for each person in your team.') }}</span>
</div>
@endif

<div class="card flush">
  @forelse ($tasks as $t)
  <div class="task {{ $t->urgency }}">
    <span class="t-ico">{{ icon($t->icon, 20) }}</span>
    <div class="t-body">
      <div class="t-title">{{ $t->title }}</div>
      <div class="t-detail">{{ $t->detail }}</div>
    </div>
    @if ($t->due_label)<span class="t-due">{{ $t->due_label }}</span>@endif
    <a class="btn {{ $t->urgency === 'info' ? 'sec' : '' }}" href="{{ url($t->url) }}">{{ $t->action }}</a>
  </div>
  @empty
  <div class="caught-up">
    <div class="ring">{{ icon('check', 32) }}</div>
    <h3 style="margin:0 0 4px; font-size:22px;">You're all caught up</h3>
    <p style="margin:0 0 16px; color:var(--muted);">Nothing is waiting for you. New tasks appear here when an assessment falls due.</p>
    <div class="btn-row" style="justify-content:center;">
      @if (tpm_role() !== 'viewer')<a class="btn sec" href="{{ url('/') }}">{{ icon('users', 15) }} Personnel</a>@else<a class="btn sec" href="{{ url('/me') }}">{{ icon('user', 15) }} My profile</a>@endif
      <a class="btn sec" href="{{ url('/opl') }}">{{ icon('book', 15) }} OPL Library</a>
    </div>
  </div>
  @endforelse
</div>

@if ($tasks)
<p class="hint">
  Red = overdue. Amber = due soon. Grey = due later this cycle.
  Everyone is assessed once per quarter; a task disappears as soon as it is done.
</p>
@endif
@endsection
