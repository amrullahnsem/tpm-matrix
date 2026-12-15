@extends('layouts.app')
@section('title', 'New Exercise · Hume Cement TPM Competency')

@section('content')
@if ($error)<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>@endif

<section class="hero" style="padding:20px 24px;">
  <span class="eyebrow">{{ icon('graduation', 14) }} Training exercises</span>
  <h1 style="font-size:28px;">New exercise</h1>
  <p>Three steps: choose the skill, write the exercise, pick who does it.</p>
</section>

<form method="post" action="{{ url('/exercises/save') }}" id="exercise-form">
  @csrf
  <h2>1. What is it for?</h2>
  <div class="card">
    <div class="grid two">
      <label>Skill
        <select name="competency_id" id="competency" required style="width:100%;">
          <option value="">Choose a skill&hellip;</option>
          @foreach ($competencies as $category => $group)
          <optgroup label="{{ $category }}">
            @foreach ($group as $c)<option value="{{ $c->id }}" @selected($c->id === $selectedCompetency)>{{ $c->name }}</option>@endforeach
          </optgroup>
          @endforeach
        </select>
      </label>
      <label>Exercise title
        <input type="text" name="title" required maxlength="150" placeholder="e.g. Lubrication basics quiz" style="width:100%;">
      </label>
    </div>
  </div>

  <h2>2. What should the person do?</h2>
  <div class="card">
    <div class="kind-pick">
      <label class="kind"><input type="radio" name="kind" value="read" checked>
        <span>{{ icon('book', 22) }}<b>Read and confirm</b><small>They read an instruction or OPL sheet, then tick that they understood it.</small></span></label>
      <label class="kind"><input type="radio" name="kind" value="quiz">
        <span>{{ icon('clipboard', 22) }}<b>Quiz</b><small>They answer multiple-choice questions. It is marked automatically.</small></span></label>
    </div>

    <label style="display:block; margin-top:16px;"><span id="instructions-label">What to read or do</span>
      <textarea name="instructions" rows="5" style="width:100%; margin-top:6px;"
                placeholder="e.g. Read OPL-M-004 (Grease points on the apron feeder). Pay attention to the grease type and the interval."></textarea>
    </label>

    <div id="quiz-part" hidden>
      <label style="display:inline-block; margin-top:14px;">Pass mark (%) {{ tip('The score needed to pass. A person who scores lower can try again.') }}<br>
        <input type="number" name="pass_mark" value="80" min="1" max="100" style="width:110px; margin-top:6px;">
      </label>
      <div id="questions" style="margin-top:14px;"></div>
      <button type="button" class="btn sec" onclick="addQuestion()">{{ icon('plus', 15) }} Add question</button>
      <p class="hint">Fill in answers A and B at least. Tap the circle beside the correct answer.</p>
    </div>
  </div>

  <h2>3. Who does it?</h2>
  <div class="card">
    <div class="toolbar">
      <label>Due date<br><input type="date" name="due_date" value="{{ $defaultDue }}" min="{{ $today }}" style="margin-top:6px;"></label>
      <div class="btn-row">
        <button type="button" class="btn sec sm" onclick="selectGaps()">{{ icon('target', 14) }} Select everyone with a gap in this skill</button>
        <button type="button" class="btn sec sm" onclick="document.querySelectorAll('.pick input').forEach(i => i.checked = false); syncSummary();">Clear</button>
      </div>
    </div>
    <div class="pick-list">
      @foreach ($people as $e)
      <label class="pick" data-employee="{{ $e->id }}">
        <input type="checkbox" name="employee_ids[]" value="{{ $e->id }}" @checked($e->id === $selectedEmployee)>
        <span>{{ $e->full_name }}<small>{{ $e->position_title }}</small></span>
        <em class="pill gap gap-flag" hidden>Has a gap</em>
      </label>
      @endforeach
    </div>
    <p class="hint">You can leave everyone unticked and give the exercise to people later from the library.</p>
  </div>

  <div class="live">
    <div class="sub" style="font-size:13.5px; color:#fff;"><span id="summary">Choose a skill to begin.</span></div>
    <div style="margin-left:auto; display:flex; gap:10px;">
      <a class="btn sec" href="{{ url('/exercises') }}">Cancel</a>
      <button class="btn" type="submit">{{ icon('check', 15) }} Create exercise</button>
    </div>
  </div>
</form>
@endsection

@push('scripts')
<script>
const GAPS = {{ Js::from((object) $gapMap) }};
const MAX_QUESTIONS = {{ \App\Http\Controllers\ExerciseController::MAX_QUESTIONS }};
let questionCount = 0;

function addQuestion() {
  if (questionCount >= MAX_QUESTIONS) return;
  questionCount += 1;
  const n = questionCount;
  const card = document.createElement('div');
  card.className = 'q-card';
  card.innerHTML = `
    <label>Question ${n}
      <input type="text" name="q${n}_text" maxlength="400" placeholder="Type the question" style="width:100%; margin-top:6px;">
    </label>
    <div class="q-options">
      ${['a', 'b', 'c', 'd'].map(letter => `
        <div class="q-opt">
          <input type="radio" name="q${n}_correct" value="${letter}" title="Mark ${letter.toUpperCase()} as the correct answer" aria-label="Answer ${letter.toUpperCase()} is correct">
          <b>${letter.toUpperCase()}</b>
          <input type="text" name="q${n}_${letter}" maxlength="250" placeholder="Answer ${letter.toUpperCase()}${letter > 'b' ? ' (optional)' : ''}">
        </div>`).join('')}
    </div>`;
  document.getElementById('questions').appendChild(card);
}

function syncKind() {
  const quiz = document.querySelector('input[name=kind]:checked').value === 'quiz';
  document.getElementById('quiz-part').hidden = !quiz;
  document.getElementById('instructions-label').textContent = quiz ? 'Introduction (optional)' : 'What to read or do';
  if (quiz && questionCount === 0) { addQuestion(); addQuestion(); addQuestion(); }
  syncSummary();
}

function syncGaps() {
  const skill = document.getElementById('competency').value;
  document.querySelectorAll('.pick[data-employee]').forEach(row => {
    row.querySelector('.gap-flag').hidden = !(GAPS[row.dataset.employee] || []).includes(skill);
  });
  syncSummary();
}

function selectGaps() {
  const skill = document.getElementById('competency').value;
  if (!skill) { document.getElementById('competency').focus(); return; }
  document.querySelectorAll('.pick[data-employee]').forEach(row => {
    row.querySelector('input').checked = (GAPS[row.dataset.employee] || []).includes(skill);
  });
  syncSummary();
}

function syncSummary() {
  const select = document.getElementById('competency');
  const skill = select.value ? select.selectedOptions[0].textContent : '';
  const picked = document.querySelectorAll('.pick input:checked').length;
  const kind = document.querySelector('input[name=kind]:checked').value === 'quiz' ? 'Quiz' : 'Read and confirm';
  document.getElementById('summary').textContent = skill
    ? `${kind} for ${skill}, given to ${picked} ${picked === 1 ? 'person' : 'people'}.`
    : 'Choose a skill to begin.';
}

document.querySelectorAll('input[name=kind]').forEach(i => i.addEventListener('change', syncKind));
document.getElementById('competency').addEventListener('change', syncGaps);
document.getElementById('exercise-form').addEventListener('change', syncSummary);
syncKind();
syncGaps();
</script>
@endpush
