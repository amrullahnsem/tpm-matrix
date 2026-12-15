@extends('layouts.app')
@section('title', $employee->full_name.' · Competency Dashboard')

@section('content')
@use('App\Services\Scoring')
@use('App\Support\Icons')
@php
  $role = tpm_role();
  $canAssess = in_array($role, ['supervisor', 'admin'], true);
  $name = $employee->full_name;
  $overall = $profile->overall;
  $pct = $overall->percentage;
  $band = fn ($value) => $value < 60 ? 'low' : ($value < 80 ? 'mid' : 'high');
  $gapItems = array_values(array_filter($profile->gaps, fn ($g) => $g->status === Scoring::GAP));
  $metCount = count(array_filter($profile->gaps, fn ($g) => $g->status === Scoring::ACHIEVED));
  $gapCount = count($gapItems);
  $unchecked = $overall->unassessed_count;
  $passed = fn (array $items) => count(array_filter($items, fn ($a) => $a->status === 'passed'));
  $base = url('/employee/'.$employee->id);
  $report = fn (string $fmt) => url('/reports/individual/download').'?employee='.urlencode($employee->id).'&fmt='.$fmt;
@endphp

@if ($message)
<div class="alert success"><span>{{ icon('check', 16) }} {{ $message }}</span></div>
@endif

<section class="hero">
  <svg class="hero-art" viewBox="0 0 420 160" preserveAspectRatio="xMaxYMax meet" fill="currentColor" aria-hidden="true">
    <rect x="160" y="8" width="56" height="152"/><path d="M166 22h44l-8 16h-28z M166 52h44l-8 16h-28z M166 82h44l-8 16h-28z" fill-opacity=".5"/>
    <path d="M216 120l190 22v10l-190-20z"/><rect x="380" y="20" width="12" height="140"/>
  </svg>
  <div style="position:relative; display:flex; justify-content:space-between; gap:18px; flex-wrap:wrap; align-items:flex-start;">
    <div>
      <span class="eyebrow">{{ icon('user', 14) }} {{ $employee->employee_number }} &middot; {{ $employee->department }}</span>
      <h1>{{ $employee->full_name }}</h1>
      <p>{{ $employee->position_title }} &nbsp;&middot;&nbsp; Supervisor: {{ $employee->supervisor ?: '-' }}
         @if ($employee->join_date) &nbsp;&middot;&nbsp; Joined {{ $employee->join_date }}@if ($employee->years_of_experience !== null) ({{ $employee->years_of_experience }} yrs)@endif
         @elseif ($employee->years_of_experience !== null) &nbsp;&middot;&nbsp; {{ $employee->years_of_experience }} yrs experience
         @endif</p>
    </div>
    @if ($canAssess)
    <div class="btn-row">
      <a class="btn" href="{{ url('/assess/'.$employee->id) }}">{{ icon('clipboard', 15) }} New Assessment</a>
      <a class="btn sec" href="{{ $report('pdf') }}">{{ icon('download', 15) }} PDF Report</a>
    </div>
    @endif
  </div>
  <div class="kpis">
    <div class="kpi hot">
      <div class="v">{{ number_format($pct, 1) }}<small>%</small></div>
      <div class="k">Overall score {{ tip('Total points divided by the maximum possible, for the skills checked so far. 80% or more is strong.') }}</div>
      <div class="bar" style="background:rgba(255,255,255,.12);"><i class="{{ $band($pct) }}" style="width:{{ $pct }}%"></i></div>
    </div>
    <div class="kpi">
      <div class="v">{{ $overall->total_rating }}<small>/{{ $overall->max_possible_rating }}</small></div>
      <div class="k">Points earned {{ tip('Each skill is rated 0 to 5. This adds up the ratings given, out of the most that could be scored.') }}</div>
    </div>
    <div class="kpi">
      <div class="v">{{ $overall->assessed_count }}<small>/{{ $overall->total_count }}</small></div>
      <div class="k">Skills checked {{ tip('How many of the skills on this job\'s list have been rated by a supervisor.') }}</div>
      <div class="bar" style="background:rgba(255,255,255,.12);"><i style="width:{{ round($overall->coverage_percentage, 2) }}%"></i></div>
    </div>
    <div class="kpi">
      <div class="v">{{ $gapCount }}</div>
      <div class="k">Skills needing training {{ tip('Skills that were rated below the level this job requires.') }}</div>
    </div>
  </div>
</section>

{{-- One-line verdict: what this page means and what to do next --}}
@if ($overall->assessed_count === 0)
<div class="card verdict-card">
  <span style="color:var(--brand);">{{ icon('clipboard', 28) }}</span>
  <div>
    <h3>{{ $name }} has not been assessed yet.</h3>
    <p>Next step: a supervisor rates each skill. It takes about 10 minutes.</p>
    @if ($canAssess)<p style="margin-top:10px;"><a class="btn" href="{{ url('/assess/'.$employee->id) }}">{{ icon('clipboard', 15) }} Start the first assessment</a></p>@endif
  </div>
</div>
@elseif ($gapItems)
<div class="card verdict-card gap">
  <span style="color:var(--bad);">{{ icon('alert', 28) }}</span>
  <div>
    <h3>{{ $name }} meets {{ $metCount }} of {{ $overall->assessed_count }} checked skills.</h3>
    <p>Next step: training for <strong>{{ $gapItems[0]->competency_name }}</strong>@if ($gapCount > 1) and {{ $gapCount - 1 }} other skill{{ $gapCount > 2 ? 's' : '' }}@endif.
       @if ($unchecked){{ $unchecked }} more skill{{ $unchecked != 1 ? 's' : '' }} still need{{ $unchecked == 1 ? 's' : '' }} to be checked.@endif</p>
  </div>
</div>
@elseif ($unchecked)
<div class="card verdict-card">
  <span style="color:var(--brand);">{{ icon('search', 28) }}</span>
  <div>
    <h3>{{ $name }} meets every skill checked so far.</h3>
    <p>Next step: {{ $unchecked }} skill{{ $unchecked != 1 ? 's' : '' }} still need{{ $unchecked == 1 ? 's' : '' }} to be checked. The {{ number_format($pct, 1) }}% score only covers what has been rated.</p>
  </div>
</div>
@else
<div class="card verdict-card ok">
  <span style="color:var(--ok);">{{ icon('shield', 28) }}</span>
  <div>
    <h3>{{ $name }} meets every required skill.</h3>
    <p>Nothing to do now. Re-assess at the next review cycle.</p>
  </div>
</div>
@endif

<h2>What to work on ({{ count($profile->action_items) }})</h2>
<div class="card">
  <table>
    <thead>
      <tr><th>How urgent {{ tip('Fix first: safety skills, top-level requirements and skills never checked. Fix soon: 2 or more levels short. Plan training: 1 level short.') }}</th>
          <th>Skill</th>
          <th class="num">Now</th><th class="num">Required</th>
          <th>What to do</th></tr>
    </thead>
    <tbody>
      @forelse ($profile->action_items as $gap)
      @php $forSkill = array_values(array_filter($assignments, fn ($a) => $a->competency_id === $gap->competency_id)); @endphp
      <tr>
        <td><span class="pill {{ strtolower($gap->priority) }}">{{ Icons::PLAIN_PRIORITY[$gap->priority] ?? $gap->priority }}</span></td>
        <td><strong>{{ $gap->competency_name }}</strong><br><span class="tag">{{ $gap->category }}</span></td>
        <td class="num">{{ $gap->rating_score ?? 'Not checked' }}</td>
        <td class="num">{{ $gap->required_score }}</td>
        <td>
          @if ($gap->status === Scoring::UNASSESSED)
            Check this skill first, before booking any training
          @elseif (in_array($gap->category, Scoring::SAFETY_CATEGORIES, true))
            Safety refresher. Must be done before working alone
          @else
            Book {{ $gap->competency_name }} training ({{ $gap->shortfall }} level{{ $gap->shortfall != 1 ? 's' : '' }} to go)
          @endif
          @if ($forSkill)
          <div style="margin-top:4px; font-size:12.5px; font-weight:700; color:var(--accent);">
            {{ $passed($forSkill) }} of {{ count($forSkill) }} exercise{{ count($forSkill) != 1 ? 's' : '' }} done
          </div>
          @endif
          @if ($canAssess && $gap->status === Scoring::GAP)
          <div style="margin-top:6px;"><a class="btn sec sm" href="{{ url('/exercises/new') }}?employee={{ urlencode($employee->id) }}&competency={{ urlencode($gap->competency_id) }}">{{ icon('plus', 13) }} Create exercise</a></div>
          @endif
        </td>
      </tr>
      @empty
      <tr><td colspan="5">Nothing to work on. Every required skill has been met.</td></tr>
      @endforelse
    </tbody>
  </table>
</div>

@if ($assignments)
<h2>Training exercises ({{ $passed($assignments) }} of {{ count($assignments) }} done)</h2>
<div class="card">
  <table>
    <thead><tr><th>Exercise</th><th>Skill</th><th>Due</th><th>Result</th><th></th></tr></thead>
    <tbody>
      @foreach ($assignments as $a)
      <tr>
        <td><strong>{{ $a->title }}</strong> <span class="tag">{{ $a->kind === 'quiz' ? 'Quiz' : 'Read' }}</span></td>
        <td>{{ $a->competency_name }}</td>
        <td>{{ $a->due_date ?: '-' }}</td>
        <td>
          @if ($a->status === 'passed')<span class="pill ok">Completed{{ $a->kind === 'quiz' ? ' · '.$a->score.'%' : '' }}</span> <small style="color:var(--muted);">{{ $a->completed_at }}</small>
          @elseif ($a->status === 'failed')<span class="pill gap">Not passed &middot; {{ $a->score }}%</span>
          @else<span class="pill un">Not started</span>
          @endif
        </td>
        <td style="text-align:right;">
          @if ($a->status !== 'passed' && $isOwnProfile)
          <a class="btn sm" href="{{ url('/training/'.$a->id) }}">{{ $a->status === 'failed' ? 'Try again' : 'Start' }}</a>
          @elseif ($a->status === 'passed' && $canAssess)
          <a class="btn sec sm" href="{{ url('/assess/'.$employee->id) }}?focus={{ urlencode($a->competency_id) }}">Re-assess</a>
          @endif
        </td>
      </tr>
      @endforeach
    </tbody>
  </table>
</div>
@endif

<h2>Skill chart {{ tip('Orange shape = current level. Dashed outline = what the job requires. Where the orange reaches the dashed line, the requirement is met. Hollow dots = not checked yet.') }}</h2>
<div class="card chart">
  <img src="{{ $base }}/chart?size=1000" alt="Competency spider chart for {{ $employee->full_name }}">
</div>

<details class="more">
  <summary>Show all {{ count($profile->gaps) }} skills in detail</summary>
  <div class="card" style="margin-top:8px;">
    <table>
      <thead>
        <tr>
          <th>Skill</th><th>Category</th>
          <th class="num">Now</th><th class="num">Required</th>
          <th class="num">Now %</th><th class="num">Required %</th>
          <th>Result</th><th>How urgent</th>
          <th class="num">Levels short {{ tip('How many rating levels below the requirement. 0 means the requirement is met.') }}</th>
        </tr>
      </thead>
      <tbody>
        @foreach ($profile->gaps as $gap)
        <tr>
          <td>{{ $gap->competency_name }}</td>
          <td><span class="tag">{{ $gap->category }}</span></td>
          <td class="num">{{ $gap->rating_score ?? 'Not checked' }}</td>
          <td class="num">{{ $gap->required_score }}</td>
          <td class="num">{{ $gap->current_percentage === null ? '-' : $gap->current_percentage.'%' }}</td>
          <td class="num">{{ $gap->required_percentage }}%</td>
          <td><span class="pill {{ $gap->status === Scoring::ACHIEVED ? 'ok' : ($gap->status === Scoring::UNASSESSED ? 'un' : 'gap') }}">{{ Icons::PLAIN_STATUS[$gap->status] ?? $gap->status }}</span></td>
          <td>@if ($gap->is_actionable)<span class="pill {{ strtolower($gap->priority) }}">{{ Icons::PLAIN_PRIORITY[$gap->priority] ?? $gap->priority }}</span>@else-@endif</td>
          <td class="num">{{ $gap->is_actionable ? $gap->shortfall : 0 }}</td>
        </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</details>

<div class="grid two">
  <div>
    <h2>Assessment History</h2>
    <div class="card">
      <table>
        <thead><tr><th>Date</th><th>Cycle</th><th>Assessor</th><th class="num">Points</th><th class="num">Overall</th></tr></thead>
        <tbody>
          @forelse ($profile->assessments as $a)
          <tr>
            <td>{{ $a->assessment_date }}</td><td>{{ $a->cycle_name }}</td>
            <td>{{ $a->assessor_name }}</td>
            <td class="num">{{ $a->total_rating }}/{{ $a->max_possible_rating }}</td>
            <td class="num">{{ number_format((float) $a->overall_percentage, 1) }}%</td>
          </tr>
          @empty
          <tr><td colspan="5">No assessments yet.@if ($canAssess) <a href="{{ url('/assess/'.$employee->id) }}">Start the first one</a>.@endif</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
  <div>
    <h2>Training History</h2>
    <div class="card">
      <table>
        <thead><tr><th>Completed</th><th>Training</th><th>Provider</th><th>Status</th></tr></thead>
        <tbody>
          @forelse ($profile->training as $t)
          <tr><td>{{ $t->completion_date }}</td><td>{{ $t->title }}</td>
              <td>{{ $t->provider ?: '-' }}</td><td>{{ $t->status }}</td></tr>
          @empty
          <tr><td colspan="4">No training recorded yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>

@if ($canAssess)
<div class="btn-row" style="margin-top:24px">
  <a class="btn" href="{{ url('/assess/'.$employee->id) }}">{{ icon('clipboard', 15) }} Record a new assessment</a>
  @if ($role === 'admin')<a class="btn sec" href="{{ url('/admin') }}?tab=training-setup">{{ icon('graduation', 15) }} Schedule / Log Training</a>@endif
  <a class="btn sec" href="{{ $report('pdf') }}">{{ icon('download', 15) }} Download report (PDF)</a>
  <a class="btn sec" href="{{ $report('xlsx') }}">{{ icon('report', 15) }} Excel</a>
</div>
@endif
@endsection
