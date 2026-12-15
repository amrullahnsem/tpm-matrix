@extends('layouts.app')
@section('title', 'Assess '.$employee->full_name)

@section('content')
@use('App\Support\Icons')
@php
  $totalSkills = $profile->overall->total_count;
  $pickerData = [];
  foreach ($allCompetencies as $c) {
      $pickerData[$c->id] = ['name' => $c->name, 'category' => $c->category, 'required' => $positionRequirements[$c->id] ?? 3];
  }
  $scaleData = array_map(fn ($r) => ['value' => $r->value, 'label' => $r->label, 'short' => Icons::SHORT_RATING[$r->value], 'pct' => $r->percentage], $ratingScale);
@endphp

@if ($saved)
<div class="alert success" style="align-items:center;">
  <span>{{ icon('check', 16) }} <strong>Assessment saved.</strong>
    {{ $employee->full_name }}'s overall score is now <strong>{{ number_format($profile->overall->percentage, 1) }}%</strong>
    ({{ $profile->overall->assessed_count }} of {{ $totalSkills }} skills checked).</span>
  <span class="btn-row">
    @if ($nextTask)
    <a class="btn sm" href="{{ url($nextTask->url) }}">{{ icon('arrow-right', 14) }} Next: {{ $nextTask->title }}</a>
    @else
    <a class="btn sm" href="{{ url('/tasks') }}">{{ icon('check', 14) }} Back to My Tasks</a>
    @endif
    <a class="btn sec sm" href="{{ url('/employee/'.$employee->id) }}">{{ icon('chart', 14) }} View profile</a>
  </span>
</div>
@endif
@if ($error)
<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>
@endif

<section class="hero" style="padding:20px 24px;">
  <span class="eyebrow">{{ icon('clipboard', 14) }} Skill assessment</span>
  <h1 style="font-size:28px;">{{ $employee->full_name }}</h1>
  <p>{{ $employee->position_title }} &middot; {{ $employee->department }}</p>
</section>

<form method="post" action="{{ url('/assess/'.$employee->id) }}" id="assess-form">
  @csrf
  <input type="hidden" name="removed_competencies" id="removed-competencies" value="">
  <input type="hidden" name="assessor_name" value="{{ $assessorName }}">

  <div class="card" style="display:flex; flex-wrap:wrap; gap:8px 28px; align-items:center;">
    <span>{{ icon('user', 15) }} Assessed by <strong>{{ $assessorName ?: 'Supervisor' }}</strong></span>
    <span>{{ icon('check', 15) }} Date <strong id="summary-date">{{ $today }}</strong></span>
    <span>{{ icon('refresh', 15) }} Review cycle <strong id="summary-cycle">{{ $currentCycle }}</strong>
      {{ tip('The review cycle is picked automatically from the date. You only need to change it when recording an older assessment.') }}</span>
    <details class="more" style="margin:0; flex-basis:100%;">
      <summary>Change date or cycle</summary>
      <div class="grid two" style="margin-top:10px; max-width:560px;">
        <label>Assessment date<br>
          <input type="date" name="assessment_date" id="assessment-date" value="{{ $today }}" required>
        </label>
        <label>Review cycle<br>
          <select name="cycle_name" id="cycle-name" required>
            @foreach ($cycles as $c)<option value="{{ $c }}" @selected($c === $currentCycle)>{{ $c }}</option>@endforeach
          </select>
        </label>
      </div>
    </details>
  </div>

  <div class="toolbar" style="margin-top:22px;">
    <h2>Rate each skill</h2>
    <span style="color:var(--muted); font-size:13px;">Tap a number. The level marked <strong>REQUIRED</strong> is what the job needs.</span>
  </div>

  <div class="card flush" id="comp-card">
    <div id="comp-body">
      @foreach ($profile->scores as $score)
      <div class="rate-row comp-row" data-comp-id="{{ $score->competency_id }}">
        <div>
          <div class="name"><span class="row-name">{{ $score->competency_name }}</span></div>
          <span class="tag">{{ $score->category }}</span>
          <div class="verdict un">&nbsp;</div>
          <button type="button" class="btn-remove">Remove this skill from the list</button>
        </div>
        <div class="rate" data-comp="{{ $score->competency_id }}" data-required="{{ $score->required_score }}" role="radiogroup" aria-label="Rating">
          @foreach ($ratingScale as $r)
          <label class="{{ $r->value === $score->required_score ? 'req' : '' }}" title="{{ $r->value }} = {{ $r->label }} ({{ $r->percentage }}%){{ $r->value === $score->required_score ? '. This is the level the job requires.' : '' }}">
            <input type="radio" name="rating_{{ $score->competency_id }}" value="{{ $r->value }}" @checked($score->rating_score === $r->value)>
            <span><b>{{ $r->value }}</b><small>{{ Icons::SHORT_RATING[$r->value] }}</small></span>
          </label>
          @endforeach
          <label class="skip" title="Leave this skill unrated for now">
            <input type="radio" name="rating_{{ $score->competency_id }}" value="" @checked($score->rating_score === null)>
            <span><small style="margin:0;">Not checked</small></span>
          </label>
        </div>
      </div>
      @endforeach
    </div>

    <div id="empty-state" style="display:none; text-align:center; padding:32px 16px; color:var(--muted); font-size:13px;">
      <div style="color:var(--brand); margin-bottom:8px;">{{ icon('clipboard', 34) }}</div>
      No skills on the list yet. Open <strong>Add or remove a skill</strong> below to add one.
    </div>
  </div>

  <details class="more" id="advanced">
    <summary>Add or remove a skill (advanced)</summary>
    <div class="card" style="margin-top:8px;">
      <p style="margin:0 0 10px; color:var(--muted); font-size:13px;">
        The list above already holds every skill this job requires. Use this only when a person
        needs an extra skill, or one does not apply to them. A <em>Remove</em> link now appears under each skill.
      </p>
      <div class="btn-row" style="align-items:center;">
        <select id="comp-picker" style="min-width:260px;">
          <option value="">Choose a skill to add&hellip;</option>
          @foreach ($allCompetencies as $c)
          <option value="{{ $c->id }}">{{ $c->name }}</option>
          @endforeach
        </select>
        <button type="button" id="btn-add" class="btn sec">{{ icon('plus', 15) }} Add skill</button>
      </div>
    </div>
  </details>

  <div class="card">
    <label>Remarks (optional)<br>
      <textarea name="remarks" rows="2" style="width:100%; margin-top:6px;" placeholder="Anything worth noting about these ratings&hellip;"></textarea>
    </label>
  </div>
</form>

{{-- Sticky live bar --}}
<div class="live">
  <div>
    <div class="big" id="live-pct">&mdash;</div>
    <div class="sub">Overall score {{ tip('Total rating divided by the maximum possible, for the skills rated so far.') }}</div>
  </div>
  <div>
    <div class="big" id="live-score">&mdash;</div>
    <div class="sub">Points / maximum</div>
  </div>
  <div>
    <div class="big" id="live-coverage">&mdash;</div>
    <div class="sub">Skills checked</div>
  </div>
  <div style="margin-left:auto; display:flex; gap:10px; align-items:center;">
    <span id="row-count-badge" style="background:rgba(255,255,255,.14); border-radius:20px; padding:4px 12px; font-size:12px; font-weight:600;">
      0 skills
    </span>
    <button class="btn" type="submit" form="assess-form">{{ icon('check', 15) }} Save assessment</button>
  </div>
</div>
@endsection

@push('scripts')
<script>
const SCALE = {{ Js::from($scaleData) }};
const ALL_COMPS = {{ Js::from((object) $pickerData) }};
const PREVIEW_URL = {{ Js::from(url('/api/scoring/preview')) }};
const CSRF = document.querySelector('meta[name="csrf-token"]').content;

function esc(text) {
  const d = document.createElement('div');
  d.textContent = text;
  return d.innerHTML.replace(/"/g, '&quot;');
}

// Build a new row
function buildRow(compId, compName, category, required) {
  const row = document.createElement('div');
  row.className = 'rate-row comp-row';
  row.dataset.compId = compId;
  const id = esc(compId);
  const buttons = SCALE.map(r => `
    <label class="${r.value === required ? 'req' : ''}" title="${r.value} = ${esc(r.label)} (${r.pct}%)">
      <input type="radio" name="rating_${id}" value="${r.value}">
      <span><b>${r.value}</b><small>${esc(r.short)}</small></span>
    </label>`).join('');
  row.innerHTML = `
    <div>
      <div class="name"><span class="row-name">${esc(compName)}</span></div>
      <span class="tag">${esc(category)}</span>
      <div class="verdict un">&nbsp;</div>
      <button type="button" class="btn-remove">Remove this skill from the list</button>
    </div>
    <div class="rate" data-comp="${id}" data-required="${required}" role="radiogroup" aria-label="Rating">
      ${buttons}
      <label class="skip" title="Leave this skill unrated for now">
        <input type="radio" name="rating_${id}" value="" checked>
        <span><small style="margin:0;">Not checked</small></span>
      </label>
    </div>`;
  return row;
}

const findRow = id => [...document.querySelectorAll('.comp-row')].find(r => r.dataset.compId === id);

// Advanced: show the remove links only while the section is open
const advanced = document.getElementById('advanced');
advanced.addEventListener('toggle', () => {
  document.getElementById('comp-card').classList.toggle('advanced-on', advanced.open);
});

// Add skill
document.getElementById('btn-add').addEventListener('click', () => {
  const picker = document.getElementById('comp-picker');
  const compId = picker.value;
  if (!compId) { picker.focus(); return; }

  if (findRow(compId)) {
    picker.style.borderColor = 'var(--bad)';
    picker.title = 'This skill is already in the list.';
    setTimeout(() => { picker.style.borderColor = ''; picker.title = ''; }, 1800);
    return;
  }

  const info = ALL_COMPS[compId] || {};
  const row = buildRow(compId, info.name || compId, info.category || '', info.required || 3);
  document.getElementById('comp-body').appendChild(row);
  row.scrollIntoView({ behavior: 'smooth', block: 'center' });

  // If previously marked as removed, unmark it
  const hiddenRem = document.getElementById('removed-competencies');
  if (hiddenRem.value) {
    hiddenRem.value = hiddenRem.value.split(',').filter(id => id && id !== compId).join(',');
  }

  picker.value = '';
  syncUI();
  refresh();
});

// Remove skill
document.getElementById('comp-body').addEventListener('click', e => {
  const btn = e.target.closest('.btn-remove');
  if (!btn) return;
  const row = btn.closest('.comp-row');
  const compId = row.dataset.compId;
  if (compId) {
    const hiddenRem = document.getElementById('removed-competencies');
    const list = hiddenRem.value ? hiddenRem.value.split(',') : [];
    if (!list.includes(compId)) {
      list.push(compId);
      hiddenRem.value = list.join(',');
    }
  }
  row.remove();
  syncUI();
  refresh();
});

// Empty state and counter
function syncUI() {
  const rows = document.querySelectorAll('#comp-body .comp-row');
  document.getElementById('empty-state').style.display = rows.length ? 'none' : 'block';
  document.getElementById('row-count-badge').textContent = rows.length + (rows.length === 1 ? ' skill' : ' skills');
}

// Live score: the server works it out with the same rules it uses on save
function refresh() {
  const ratings = {}, required = {};
  document.querySelectorAll('.rate[data-comp]').forEach(group => {
    const id = group.dataset.comp;
    const need = Number(group.dataset.required);
    required[id] = need;
    const picked = group.querySelector('input:checked');
    const verdict = group.closest('.comp-row').querySelector('.verdict');
    if (!picked || picked.value === '') {
      verdict.className = 'verdict un';
      verdict.textContent = 'Not checked yet. The job requires level ' + need + '.';
      return;
    }
    const value = Number(picked.value);
    ratings[id] = value;
    if (value >= need) {
      verdict.className = 'verdict ok';
      verdict.textContent = 'Meets the requirement.';
    } else {
      const short = need - value;
      verdict.className = 'verdict gap';
      verdict.textContent = 'Needs training: ' + short + ' level' + (short === 1 ? '' : 's') + ' below required.';
    }
  });

  fetch(PREVIEW_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
    body: JSON.stringify({ ratings, required })
  })
  .then(r => r.json())
  .then(d => {
    if (d.error || d.overallPercentage === undefined) return;
    document.getElementById('live-pct').textContent      = Number(d.overallPercentage).toFixed(1) + '%';
    document.getElementById('live-score').textContent    = d.totalRating + '/' + d.maxPossibleRating;
    document.getElementById('live-coverage').textContent = d.assessedCount + ' of ' + (d.assessedCount + d.unassessedCount);
  })
  .catch(() => {});
}

// Wire change events
const form = document.getElementById('assess-form');
form.addEventListener('change', e => {
  if (e.target.matches('.rate input')) refresh();
  if (e.target.id === 'assessment-date') {
    document.getElementById('summary-date').textContent = e.target.value;
    // pick the review cycle that matches the chosen date
    const d = new Date(e.target.value);
    if (!isNaN(d)) {
      const name = d.getFullYear() + ' Q' + (Math.floor(d.getMonth() / 3) + 1) + ' Periodic Review';
      const select = document.getElementById('cycle-name');
      if (![...select.options].some(o => o.value === name)) select.add(new Option(name, name));
      select.value = name;
      document.getElementById('summary-cycle').textContent = name;
    }
  }
  if (e.target.id === 'cycle-name') document.getElementById('summary-cycle').textContent = e.target.value;
});

// Init
syncUI();
refresh();

// Arriving from "Re-assess": jump to that skill and highlight it
const focusId = new URLSearchParams(location.search).get('focus');
const focusRow = focusId && findRow(focusId);
if (focusRow) {
  focusRow.classList.add('focus-row');
  focusRow.scrollIntoView({ block: 'center' });
}
</script>
@endpush
