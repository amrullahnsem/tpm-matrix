@extends('layouts.app')
@section('title', ($view === 'team' ? 'My Team' : 'Personnel').' · Hume Cement TPM Competency')

@php
  $user = tpm_user() ?? [];
  $role = tpm_role();
  $total = count($rows);
@endphp

@section('hero')
<section class="hero">
  <svg class="hero-art" viewBox="0 0 420 160" preserveAspectRatio="xMaxYMax meet" fill="currentColor" aria-hidden="true">
    <rect x="20" y="60" width="34" height="100" rx="4"/><rect x="60" y="44" width="34" height="116" rx="4"/><rect x="100" y="60" width="34" height="100" rx="4"/>
    <rect x="160" y="8" width="56" height="152"/><path d="M166 22h44l-8 16h-28z M166 52h44l-8 16h-28z M166 82h44l-8 16h-28z" fill-opacity=".5"/>
    <path d="M216 120l190 22v10l-190-20z"/><rect x="380" y="20" width="12" height="140"/>
  </svg>
  @if ($view === 'team')
  <span class="eyebrow">{{ icon('users', 14) }} My Team</span>
  <h1>Welcome, {{ ($user['display_name'] ?? '') ?: ($user['username'] ?? '') }}</h1>
  <p>
    @if ($counts['due'])<strong>{{ $counts['due'] }} of your {{ $total }} staff {{ $counts['due'] == 1 ? 'is' : 'are' }} due for an assessment.</strong> Start with the people at the top of the list.
    @elseif ($counts['gap'])Everyone has been assessed. <strong>{{ $counts['gap'] }} {{ $counts['gap'] == 1 ? 'person has' : 'people have' }} skill gaps</strong> that need training.
    @else Everyone on your team is assessed and meets their requirements.
    @endif
  </p>
  @else
  <span class="eyebrow">{{ icon('factory', 14) }} Plant Personnel Directory</span>
  <h1>{{ $selectedDept ?: 'Whole Plant' }}</h1>
  <p>Assess, track and close skill gaps across the plant, from the crusher to the kiln, cement mill and packing plant.</p>
  @endif
  <div class="kpis">
    <div class="kpi"><div class="v">{{ $total }}</div><div class="k">{{ $view === 'team' ? 'People in my team' : 'People listed' }}</div></div>
    <div class="kpi {{ $counts['due'] ? 'hot' : '' }}"><div class="v">{{ $counts['due'] }}</div><div class="k">Due for assessment {{ tip('Never assessed, or not yet assessed in this review cycle.') }}</div></div>
    <div class="kpi"><div class="v">{{ $counts['gap'] }}</div><div class="k">Have skill gaps {{ tip('At least one skill is rated below what the job requires.') }}</div></div>
    <div class="kpi"><div class="v">{{ $counts['ok'] }}</div><div class="k">All good {{ tip('Every required skill has been checked and meets the requirement.') }}</div></div>
  </div>
</section>
@endsection

@section('content')
<div class="toolbar">
  <div class="btn-row" style="align-items:center;">
    @if ($hasTeam)
    <div class="seg" role="tablist" aria-label="Which people to show">
      <a href="{{ url('/?view=team') }}" class="{{ $view === 'team' ? 'on' : '' }}">{{ icon('users', 14) }} My team</a>
      <a href="{{ url('/?view=all') }}" class="{{ $view === 'all' ? 'on' : '' }}">{{ icon('factory', 14) }} Whole plant</a>
    </div>
    @else
    <h2>{{ $selectedDept ?: 'All Departments' }}</h2>
    @endif
  </div>
  <div class="btn-row" style="align-items:center;">
    @if ($view === 'all')
    <form method="get" action="{{ url('/') }}" style="margin:0; display:flex; align-items:center; gap:8px;">
      <input type="hidden" name="view" value="all">
      <label for="dept" style="display:inline-flex; align-items:center; gap:6px; color:var(--muted);">{{ icon('search', 15) }}</label>
      <select id="dept" name="dept" onchange="this.form.submit()" style="font-weight:600; min-width:230px;">
        <option value="">All Configured Departments</option>
        @foreach ($departments as $d)
        <option value="{{ $d }}" @selected($selectedDept === $d)>{{ $d }}</option>
        @endforeach
      </select>
    </form>
    @endif
    @if ($role === 'admin')
    <a href="{{ url('/admin/employees') }}" class="btn sec">{{ icon('settings', 15) }} Manage Employee Setup</a>
    @endif
  </div>
</div>

<div class="card">
  @if ($rows)
  <div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th>Employee</th>
        <th>Status {{ tip('What needs doing next for this person. People who need attention are listed first.') }}</th>
        <th>Overall score {{ tip('Total rating divided by the maximum possible, for the skills checked so far.') }}</th>
        <th>Skills checked {{ tip('How many of the skills on this person\'s list have been rated.') }}</th>
        <th>Last assessed</th>
        <th style="text-align:right">What to do</th>
      </tr>
    </thead>
    <tbody>
      @foreach ($rows as $r)
      @php
        $e = $r['employee'];
        $parts = preg_split('/\s+/', trim($e->full_name));
        $initials = mb_substr($parts[0], 0, 1).(count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '');
        $statusIcon = ['due' => 'clipboard', 'gap' => 'alert', 'partial' => 'search'][$r['status']] ?? 'check';
      @endphp
      <tr>
        <td>
          <div class="person">
            <span class="avatar">{{ $initials }}</span>
            <span>
              <a href="{{ url('/employee/'.$e->id) }}">{{ $e->full_name }}</a>
              <small>{{ $e->employee_number }} &middot; {{ $e->position_title }} &middot; {{ $e->department }}</small>
            </span>
          </div>
        </td>
        <td><span class="status {{ $r['status'] }}">{{ icon($statusIcon, 14) }} {{ $r['status_label'] }}</span></td>
        <td>
          @if ($r['assessed'])
          <div class="mini">
            <div class="bar"><i class="{{ $r['percentage'] < 60 ? 'low' : ($r['percentage'] < 80 ? 'mid' : 'high') }}" style="width:{{ $r['percentage'] }}%"></i></div>
            <b>{{ number_format($r['percentage'], 0) }}%</b>
          </div>
          @else<span style="color:var(--muted);">No score yet</span>@endif
        </td>
        <td class="num" style="text-align:left;">{{ $r['assessed'] }} of {{ $r['total'] }}</td>
        <td>{{ $r['last_date'] ?: ($r['assessed'] ? 'No date recorded' : 'Never') }}</td>
        <td style="text-align:right">
          <div class="btn-row" style="justify-content:flex-end;">
            @if (in_array($r['status'], ['due', 'partial'], true))
            <a class="btn sm" href="{{ url('/assess/'.$e->id) }}">{{ icon('clipboard', 14) }} Assess now</a>
            <a class="btn sec sm" href="{{ url('/employee/'.$e->id) }}">{{ icon('chart', 14) }} Profile</a>
            @else
            <a class="btn sm" href="{{ url('/employee/'.$e->id) }}">{{ icon('chart', 14) }} {{ $r['status'] === 'gap' ? 'See gaps' : 'Profile' }}</a>
            <a class="btn sec sm" href="{{ url('/assess/'.$e->id) }}">{{ icon('clipboard', 14) }} Assess</a>
            @endif
          </div>
        </td>
      </tr>
      @endforeach
    </tbody>
  </table>
  </div>
  @else
  <div style="padding:36px; text-align:center; color:var(--muted);">
    <div style="color:var(--brand); margin-bottom:8px;">{{ icon('users', 34) }}</div>
    <p style="margin:0 0 6px; font-weight:700; font-size:16px; color:var(--ink);">No personnel recorded for this department.</p>
    <p style="margin:0 0 14px; font-size:13px;">Choose another department above{{ $role === 'admin' ? ', or add people in Plant Setup' : '' }}.</p>
    @if ($role === 'admin')<a href="{{ url('/admin/employees') }}" class="btn">{{ icon('plus', 15) }} Add people</a>@endif
  </div>
  @endif
</div>
<p class="note">
  Skills are rated 0&ndash;5 against what each person's job requires. A skill that has never been
  checked is shown as <em>Not checked yet</em>. It is not counted as zero.
</p>
@endsection
