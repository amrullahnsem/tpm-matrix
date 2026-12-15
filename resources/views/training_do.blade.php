@extends('layouts.app')
@section('title', $assignment->title.' · Training')

@section('content')
@php
  $passed = $assignment->status === 'passed';
  $failed = $assignment->status === 'failed';
  $quiz = $assignment->kind === 'quiz';
  $questions = $exercise->questions ?? [];
  $attempts = (int) $assignment->attempts;
@endphp

<section class="hero" style="padding:20px 24px;">
  <span class="eyebrow">{{ icon('graduation', 14) }} Training &middot; {{ $assignment->competency_name }}</span>
  <h1 style="font-size:28px;">{{ $assignment->title }}</h1>
  <p>
    {{ $quiz ? 'Quiz' : 'Read and confirm' }}
    @if ($quiz)&middot; {{ count($questions) }} question{{ count($questions) != 1 ? 's' : '' }} &middot; pass mark {{ $assignment->pass_mark }}%@endif
    @if ($assignment->due_date)&middot; due {{ $assignment->due_date }}@endif
    @if ($assignment->assigned_by)&middot; set by {{ $assignment->assigned_by }}@endif
  </p>
</section>

@if ($error)<div class="alert error"><span>{{ $error }}</span></div>@endif

@if ($passed)
<div class="card verdict-card ok">
  <span style="color:var(--ok);">{{ icon('shield', 28) }}</span>
  <div>
    <h3>{{ $justSubmitted ? 'Well done. Exercise completed.' : 'Completed' }}{{ $quiz ? ' Score: '.$assignment->score.'%' : '' }}</h3>
    <p>Finished on {{ $assignment->completed_at }}{{ $attempts > 1 ? " after $attempts tries" : '' }}.
       It now shows in the training history, and the supervisor has been asked to confirm the new skill level.</p>
    <p style="margin-top:10px;" class="btn-row">
      <a class="btn" href="{{ url('/tasks') }}">{{ icon('check', 15) }} Back to My Tasks</a>
      <a class="btn sec" href="{{ url('/employee/'.$assignment->employee_id) }}">{{ icon('chart', 15) }} See {{ $isOwner ? 'my' : 'the' }} profile</a>
    </p>
  </div>
</div>
@elseif ($failed)
<div class="card verdict-card gap">
  <span style="color:var(--bad);">{{ icon('alert', 28) }}</span>
  <div>
    <h3>Not passed yet. Score: {{ $assignment->score }}%</h3>
    <p>You need {{ $assignment->pass_mark }}% to pass. {{ $isOwner ? 'Read the questions again and have another try below.' : '' }}</p>
  </div>
</div>
@endif

@if ($review)
<div class="card">
  <h3>Your answers</h3>
  @foreach ($review as $r)
  <div style="display:flex; gap:10px; padding:6px 0; align-items:flex-start;">
    <span style="color:var(--{{ $r->correct ? 'ok' : 'bad' }}); flex-shrink:0;">{{ icon($r->correct ? 'check' : 'alert', 18) }}</span>
    <span>{{ $r->position }}. {{ $r->question }} <strong style="color:var(--{{ $r->correct ? 'ok' : 'bad' }});">{{ $r->correct ? 'Correct' : 'Not correct' }}</strong></span>
  </div>
  @endforeach
</div>
@endif

@if (! $isOwner && ! $passed)
<p class="note">This is a preview. Only <strong>{{ $assignment->employee_name }}</strong> can complete this exercise, from their own My Tasks.</p>
@endif

@if (! $passed)
<form method="post" action="{{ url('/training/'.$assignment->id.'/submit') }}">
  @csrf
  @if ($exercise && $exercise->instructions !== '')
  <div class="card">
    <h3>{{ $quiz ? 'Before you start' : 'What to read or do' }}</h3>
    <div style="white-space:pre-wrap; font-size:15px;">{{ $exercise->instructions }}</div>
  </div>
  @endif

  @if ($quiz)
  @foreach ($questions as $q)
  <div class="card">
    <h3 style="font-family:var(--font); font-size:16px;">{{ $q->position }}. {{ $q->question }}</h3>
    <div class="opts">
      @foreach ($q->options as [$letter, $text])
      <label class="opt">
        <input type="radio" name="answer_{{ $q->id }}" value="{{ $letter }}" @checked(($answers[$q->id] ?? '') === $letter) @disabled(! $isOwner)>
        <span><b>{{ strtoupper($letter) }}</b> {{ $text }}</span>
      </label>
      @endforeach
    </div>
  </div>
  @endforeach
  @else
  <div class="card">
    <label class="opt">
      <input type="checkbox" name="confirmed" value="1" @disabled(! $isOwner)>
      <span>I have read and understood this.</span>
    </label>
  </div>
  @endif

  @if ($isOwner)
  <div class="live">
    <div class="sub" style="font-size:13.5px; color:#fff;">
      {{ $quiz ? 'Answer every question, then submit. You can try again if you do not pass.' : 'Tick the box when you have read it, then mark it as completed.' }}
    </div>
    <div style="margin-left:auto; display:flex; gap:10px;">
      <a class="btn sec" href="{{ url('/tasks') }}">Later</a>
      <button class="btn" type="submit">{{ icon('check', 15) }} {{ $quiz ? 'Submit answers' : 'Mark as completed' }}</button>
    </div>
  </div>
  @endif
</form>
@endif
@endsection
