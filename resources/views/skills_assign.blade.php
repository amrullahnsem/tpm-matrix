@extends('layouts.app')
@section('title', 'Assign Skills · Hume Cement TPM Competency')

@section('hero')
<section class="hero">
  <span class="eyebrow">{{ icon('clipboard', 14) }} Assign skills</span>
  <h1>Set the skills your people must complete</h1>
  <p>Choose a department, tick the people, tick the skills. Each person then sees them under <strong>My Skills</strong>.</p>
</section>
@endsection

@section('content')
@php $hasPeople = $people->isNotEmpty(); @endphp
@if ($message)<div class="alert success"><span>{{ icon('check', 16) }} {{ $message }}</span></div>@endif
@if ($error)<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>@endif

<div class="steps">
  {{-- Step 1: department --}}
  <div class="card step-card" style="margin:0;">
    <h3><b>1</b> Choose a department</h3>
    <form method="get" action="{{ url('/skills') }}" style="margin:8px 0 0 36px;">
      <select name="dept" onchange="this.form.submit()" aria-label="Department" style="min-width:260px;">
        <option value="">Select a department</option>
        @foreach ($departments as $d)
        <option value="{{ $d }}" @selected($d === $dept)>{{ $d }}</option>
        @endforeach
      </select>
      <noscript><button class="btn sec" type="submit">Show people</button></noscript>
    </form>
    @if (! $departments)<p class="hint" style="margin-left:36px;">No people are set up yet. Ask the administrator to add them in Plant Setup.</p>@endif
  </div>

  <form method="post" action="{{ url('/skills/assign') }}" id="assign-form" class="steps">
    @csrf
    <input type="hidden" name="dept" value="{{ $dept }}">

    {{-- Step 2: people --}}
    <div class="card step-card {{ $dept === '' ? 'off' : '' }}" style="margin:0;">
      <div class="toolbar" style="margin-bottom:4px;">
        <h3 style="margin:0;"><b>2</b> Tick the people</h3>
        @if ($hasPeople)
        <label class="check"><input type="checkbox" id="all-people" onchange="tickAll(this.checked)"> <span>Select everyone ({{ $people->count() }})</span></label>
        @endif
      </div>
      @if ($dept === '')
      <p class="hint">Choose a department first.</p>
      @elseif (! $hasPeople)
      <p class="hint">Nobody is set up in {{ $dept }} yet.</p>
      @else
      <div class="pick-list" style="margin-left:36px;">
        @foreach ($people as $e)
        @php $already = $assignedCount[$e->id] ?? 0; @endphp
        <label class="pick">
          <input type="checkbox" name="employee_ids[]" value="{{ $e->id }}" onchange="updateSummary()">
          <span>{{ $e->full_name }}
            <small>{{ $e->position_title }}{{ $already ? ' · '.$already.' skill'.($already != 1 ? 's' : '').' already assigned' : '' }}</small>
          </span>
        </label>
        @endforeach
      </div>
      @endif
    </div>

    {{-- Step 3: skills --}}
    <div class="card step-card {{ $hasPeople ? '' : 'off' }}" style="margin:0;">
      <h3><b>3</b> Tick the skills they must complete</h3>
      <p class="hint">A skill with an exercise is passed when the person completes it. A skill without one is assessed by you.</p>
      <div style="margin-left:36px;">
        @foreach ($categories as $category => $skills)
        <div class="skill-group">{{ $category }}</div>
        <div class="pick-list" style="max-height:none;">
          @foreach ($skills as $c)
          @php $ready = $exerciseCount[$c->id] ?? 0; @endphp
          <label class="pick">
            <input type="checkbox" name="competency_ids[]" value="{{ $c->id }}" onchange="updateSummary()" @disabled(! $hasPeople)>
            <span>{{ $c->name }}
              <small>{{ $ready ? $ready.' exercise'.($ready != 1 ? 's' : '').' ready' : 'No exercise yet: you assess' }}</small>
            </span>
          </label>
          @endforeach
        </div>
        @endforeach
      </div>
    </div>

    {{-- Step 4: due date and confirm --}}
    <div class="card step-card {{ $hasPeople ? '' : 'off' }}" style="margin:0;">
      <h3><b>4</b> Set a due date and assign</h3>
      <div style="margin:10px 0 0 36px; display:flex; gap:12px 16px; flex-wrap:wrap; align-items:flex-end;">
        <label style="display:grid; gap:5px;">Complete by
          <input type="date" name="due_date" value="{{ $defaultDue }}" min="{{ $today }}">
        </label>
        <button type="submit" class="btn" id="assign-btn" disabled style="opacity:.5;">{{ icon('check', 15) }} Assign skills</button>
        <span class="hint" id="summary" style="margin:0 0 8px;">Tick at least one person and one skill.</span>
      </div>
    </div>
  </form>
</div>

@if ($dept !== '')
<h2>Assigned in {{ $dept }}</h2>
@if (! $rows)
<div class="card"><p class="hint" style="margin:0;">No skills have been assigned in this department yet.</p></div>
@else
<div class="card">
  <div class="table-wrap">
  <table>
    <thead><tr><th>Person</th><th>Skill</th><th>Due</th><th>Status</th><th></th></tr></thead>
    <tbody>
      @foreach ($rows as $row)
      @foreach ($row['items'] as $i)
      <tr>
        <td>@if ($loop->first)<div class="person"><span><a href="{{ url('/employee/'.$row['person']->id) }}">{{ $row['person']->full_name }}</a>
            <small>{{ $row['done'] }} of {{ count($row['items']) }} passed</small></span></div>@endif</td>
        <td>{{ $i->competency_name }}</td>
        <td>{{ $i->due ? $i->due->format('d M Y') : '-' }}</td>
        <td>
          @if ($i->state === 'passed')<span class="status ok">{{ icon('check', 13) }} Passed{{ $i->by_exercise ? ' by exercise' : '' }}</span>
          @elseif ($i->overdue)<span class="status gap">Overdue</span>
          @elseif ($i->state === 'todo')<span class="status due">Doing exercise {{ $i->exercises_done }}/{{ count($i->exercises) }}</span>
          @else<span class="status partial">Waiting for your assessment</span>
          @endif
        </td>
        <td>
          <div class="btn-row" style="justify-content:flex-end;">
            @if ($i->state === 'assess')
            <a class="btn sm" href="{{ url('/assess/'.$row['person']->id) }}?focus={{ urlencode($i->competency_id) }}">Assess</a>
            @endif
            <form method="post" action="{{ url('/skills/remove') }}" style="margin:0;"
                  data-confirm="Remove {{ $i->competency_name }} from {{ $row['person']->full_name }}?" onsubmit="return confirm(this.dataset.confirm);">
              @csrf
              <input type="hidden" name="id" value="{{ $i->id }}"><input type="hidden" name="dept" value="{{ $dept }}">
              <button type="submit" class="btn sec sm">Remove</button>
            </form>
          </div>
        </td>
      </tr>
      @endforeach
      @endforeach
    </tbody>
  </table>
  </div>
</div>
@endif
@endif
@endsection

@push('scripts')
<script>
const PEOPLE = 'input[name="employee_ids[]"]', SKILLS = 'input[name="competency_ids[]"]';
function tickAll(on) {
  document.querySelectorAll(PEOPLE).forEach(function (box) { box.checked = on; });
  updateSummary();
}
function updateSummary() {
  var people = document.querySelectorAll(PEOPLE + ':checked').length;
  var skills = document.querySelectorAll(SKILLS + ':checked').length;
  var btn = document.getElementById('assign-btn');
  var ready = people > 0 && skills > 0;
  btn.disabled = !ready;
  btn.style.opacity = ready ? 1 : .5;
  document.getElementById('summary').textContent = ready
    ? skills + (skills === 1 ? ' skill' : ' skills') + ' for ' + people + (people === 1 ? ' person' : ' people') + '.'
    : 'Tick at least one person and one skill.';
  var all = document.getElementById('all-people');
  if (all) all.checked = people > 0 && people === document.querySelectorAll(PEOPLE).length;
}
updateSummary();
</script>
@endpush
