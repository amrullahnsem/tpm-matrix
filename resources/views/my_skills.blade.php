@extends('layouts.app')
@section('title', 'My Skills · Hume Cement TPM Competency')

@php $total = count($items); @endphp

@section('hero')
<section class="hero">
  <span class="eyebrow">{{ icon('target', 14) }} My skills</span>
  <h1>Skills you need to complete</h1>
  <p>
    @if (! $employee)Your sign-in is not linked to a person in the matrix yet.
    @elseif (! $items)Nothing has been assigned to you yet.
    @elseif ($todo)<strong>{{ $todo }} skill{{ $todo != 1 ? 's' : '' }}</strong> {{ $todo == 1 ? 'has' : 'have' }} an exercise waiting for you.
    @elseif ($done === $total)All done. Every assigned skill is passed.
    @else Nothing for you to do right now. Your supervisor will assess the rest.
    @endif
  </p>
  @if ($items)
  <div class="kpis">
    <div class="kpi"><div class="v">{{ $total }}</div><div class="k">Assigned to you</div></div>
    <div class="kpi {{ $todo ? 'hot' : '' }}"><div class="v">{{ $todo }}</div><div class="k">Waiting for you</div></div>
    <div class="kpi"><div class="v">{{ $done }}<small>/{{ $total }}</small></div><div class="k">Passed</div></div>
  </div>
  @endif
</section>
@endsection

@section('content')
@if (! $employee)
<div class="card"><p style="margin:0;">Ask the administrator to add you under Plant Setup, then sign in again.</p></div>
@elseif (! $items)
<div class="card caught-up">
  <div class="ring">{{ icon('check', 30) }}</div>
  <h3>No skills assigned</h3>
  <p class="hint">When your supervisor assigns skills to you, they appear here.</p>
</div>
@else
<div class="card flush">
  @foreach ($items as $i)
  @php $count = count($i->exercises); $next = $i->next_exercise; @endphp
  <div class="skill-row">
    <div class="s-body">
      <div class="s-title">{{ $i->competency_name }}</div>
      <div class="s-detail">
        @if ($i->state === 'passed')
          {{ $i->by_exercise ? 'Exercise'.($count != 1 ? 's' : '').' completed.' : "Rated level {$i->rating}. The job needs level {$i->required}." }}
        @elseif ($i->state === 'todo')
          {{ $i->exercises_done }} of {{ $count }} exercise{{ $count != 1 ? 's' : '' }} done.
          Next: {{ $next->title }}{{ $next->status === 'failed' ? " (last try {$next->score}%)" : '' }}.
        @else
          No exercise for this skill. Your supervisor will assess you directly.
        @endif
        @if ($i->due && $i->state !== 'passed')&middot; Due {{ $i->due->format('d M Y') }}@endif
        @if ($i->assigned_by)&middot; Assigned by {{ $i->assigned_by }}@endif
      </div>
    </div>
    @if ($i->state === 'passed')<span class="status ok">{{ icon('check', 13) }} Passed</span>
    @elseif ($i->overdue)<span class="status gap">Overdue</span>
    @elseif ($i->state === 'todo')<span class="status due">To do</span>
    @else<span class="status partial">With your supervisor</span>
    @endif
    @if ($i->state === 'todo')
    <a class="btn" href="{{ url('/training/'.$next->id) }}">{{ $next->status === 'failed' ? 'Try again' : 'Start' }}</a>
    @endif
  </div>
  @endforeach
</div>
<p class="hint">A skill is passed when you complete its exercise. A skill without an exercise is passed when your supervisor rates you at the level your job needs.</p>
@endif
@endsection
