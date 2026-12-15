@extends('layouts.app')
@section('title', 'Training Exercises · Hume Cement TPM Competency')

@section('content')
@php
  $total = count($assignments);
  $done = count(array_filter($assignments, fn ($a) => $a->status === 'passed'));
  $available = count(array_filter($exercises, fn ($x) => $x->is_active));
@endphp
@if ($message)<div class="alert success"><span>{{ icon('check', 16) }} {{ $message }}</span></div>@endif
@if ($error)<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>@endif

<section class="hero">
  <div style="position:relative; display:flex; justify-content:space-between; gap:16px; flex-wrap:wrap; align-items:flex-start;">
    <div>
      <span class="eyebrow">{{ icon('graduation', 14) }} Training exercises</span>
      <h1>Close skill gaps</h1>
      <p>Set a short exercise for a skill, give it to the people who need it, and follow their results here.</p>
    </div>
    <a class="btn" href="{{ url('/exercises/new') }}">{{ icon('plus', 15) }} Create exercise</a>
  </div>
  <div class="kpis">
    <div class="kpi"><div class="v">{{ $available }}</div><div class="k">Exercises available</div></div>
    <div class="kpi {{ $total - $done ? 'hot' : '' }}"><div class="v">{{ $total - $done }}</div><div class="k">Still to be completed</div></div>
    <div class="kpi"><div class="v">{{ $done }}<small>/{{ $total }}</small></div><div class="k">Completed</div></div>
  </div>
</section>

<h2>Who is doing what</h2>
<div class="card">
  <div class="table-wrap">
  <table>
    <thead>
      <tr><th>Person</th><th>Exercise</th><th>Skill</th><th>Due</th><th>Result</th>
          <th class="num">Tries {{ tip('How many times the person has submitted this exercise.') }}</th><th></th></tr>
    </thead>
    <tbody>
      @forelse ($assignments as $a)
      <tr>
        <td><a href="{{ url('/employee/'.$a->employee_id) }}"><strong>{{ $a->employee_name }}</strong></a></td>
        <td>{{ $a->title }} <span class="tag">{{ $a->kind === 'quiz' ? 'Quiz' : 'Read' }}</span></td>
        <td>{{ $a->competency_name }}</td>
        <td>{{ $a->due_date ?: '-' }}</td>
        <td>
          @if ($a->status === 'passed')<span class="pill ok">Completed{{ $a->kind === 'quiz' ? ' · '.$a->score.'%' : '' }}</span>
          @elseif ($a->status === 'failed')<span class="pill gap">Not passed &middot; {{ $a->score }}%</span>
          @elseif ($a->due_date && $a->due_date < $today)<span class="pill gap">Overdue</span>
          @else<span class="pill un">Not started</span>
          @endif
          @if ($a->completed_at) <small style="color:var(--muted);">{{ $a->completed_at }}</small>@endif
        </td>
        <td class="num">{{ (int) $a->attempts }}</td>
        <td style="text-align:right;">
          @if ($a->status === 'passed')
          <a class="btn sm" href="{{ url('/assess/'.$a->employee_id) }}?focus={{ urlencode($a->competency_id) }}">{{ icon('target', 14) }} Re-assess</a>
          @else
          <a class="btn sec sm" href="{{ url('/training/'.$a->id) }}">Preview</a>
          @endif
        </td>
      </tr>
      @empty
      <tr><td colspan="7" style="text-align:center; padding:28px;">
        Nobody has been given an exercise yet. <a href="{{ url('/exercises/new') }}">Create the first one</a>.
      </td></tr>
      @endforelse
    </tbody>
  </table>
  </div>
</div>

<h2>Exercise library</h2>
<div class="card">
  <div class="table-wrap">
  <table>
    <thead>
      <tr><th>Exercise</th><th>Skill</th><th>Type</th><th class="num">Given to</th><th class="num">Completed</th><th style="text-align:right;">Actions</th></tr>
    </thead>
    <tbody>
      @forelse ($exercises as $x)
      <tr style="{{ $x->is_active ? '' : 'opacity:.6;' }}">
        <td><strong>{{ $x->title }}</strong>@if ($x->created_by)<br><small style="color:var(--muted);">by {{ $x->created_by }}</small>@endif</td>
        <td>{{ $x->competency_name }}</td>
        <td>{{ $x->kind === 'quiz' ? 'Quiz · '.$x->question_count.' question'.($x->question_count != 1 ? 's' : '').' · pass '.$x->pass_mark.'%' : 'Read and confirm' }}</td>
        <td class="num">{{ $x->assigned_count }}</td>
        <td class="num">{{ $x->passed_count }}</td>
        <td>
          <div class="btn-row" style="justify-content:flex-end;">
            @if ($x->is_active)
            <button type="button" class="btn sm" data-id="{{ $x->id }}" data-title="{{ $x->title }}" onclick="openAssign(this)">{{ icon('users', 14) }} Give to people</button>
            @endif
            <form method="post" action="{{ url('/exercises/active') }}" style="margin:0;">
              @csrf
              <input type="hidden" name="id" value="{{ $x->id }}">
              <input type="hidden" name="active" value="{{ $x->is_active ? '0' : '1' }}">
              <button type="submit" class="btn sec sm">{{ $x->is_active ? 'Retire' : 'Bring back' }}</button>
            </form>
          </div>
        </td>
      </tr>
      @empty
      <tr><td colspan="6" style="text-align:center; padding:28px;">No exercises yet.</td></tr>
      @endforelse
    </tbody>
  </table>
  </div>
</div>

<dialog id="dlg-assign" class="dlg">
  <form method="post" action="{{ url('/exercises/assign') }}">
    @csrf
    <input type="hidden" name="exercise_id">
    <h3>Give to people</h3>
    <p style="margin:0; color:var(--muted);" id="assign-title"></p>
    <label>Due date
      <input type="date" name="due_date" min="{{ $today }}">
    </label>
    <div class="pick-list">
      @foreach ($people as $e)
      <label class="pick"><input type="checkbox" name="employee_ids[]" value="{{ $e->id }}"> <span>{{ $e->full_name }}<small>{{ $e->position_title }}</small></span></label>
      @endforeach
    </div>
    <div class="dlg-actions">
      <button type="button" class="btn sec" onclick="this.closest('dialog').close()">Cancel</button>
      <button type="submit" class="btn">{{ icon('check', 15) }} Give exercise</button>
    </div>
  </form>
</dialog>
@endsection

@push('scripts')
<script>
function openAssign(button) {
  const dialog = document.getElementById('dlg-assign');
  const form = dialog.querySelector('form');
  const token = form.elements['_token'].value;
  form.reset();
  form.elements['_token'].value = token;
  form.elements['exercise_id'].value = button.dataset.id;
  document.getElementById('assign-title').textContent = button.dataset.title;
  dialog.showModal();
}
</script>
@endpush
