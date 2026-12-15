@extends('layouts.app')
@section('title', 'Plant Setup · Hume Cement TPM Competency')

@section('content')
@php
  $tab = fn (string $name) => $activeTab === $name ? 'active' : '';
  $count = fn (string $status) => count(array_filter($records, fn ($r) => $r->status === $status));
  $th = 'padding:9px 12px; font-size:11.5px;';
@endphp
<section class="hero">
  <span class="eyebrow">{{ icon('factory', 14) }} Plant Setup &middot; for the TPM coordinator</span>
  <h1>People, Departments &amp; Training</h1>
  <p>Set up in order: departments, then job positions, then people.</p>
</section>

@if ($message)
<div class="alert success">
  <span><strong>Notice:</strong> {{ $message }}</span>
  <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
</div>
@endif
@if ($error)
<div class="alert error">
  <span><strong>Error:</strong> {{ $error }}</span>
  <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
</div>
@endif

{{-- Setup checklist: where things stand and what still needs fixing --}}
<div class="card checklist">
  <a class="step" href="{{ url('/admin') }}?tab=departments"><b>1</b><span><strong>{{ $checklist->departments }}</strong> departments</span></a>
  <span class="arrow">{{ icon('arrow-right', 16) }}</span>
  <a class="step" href="{{ url('/admin') }}?tab=positions"><b>2</b><span><strong>{{ $checklist->positions }}</strong> job positions</span></a>
  <span class="arrow">{{ icon('arrow-right', 16) }}</span>
  <a class="step" href="{{ url('/admin') }}?tab=employee-setup"><b>3</b><span><strong>{{ $checklist->people }}</strong> people</span></a>
  <div class="todo">
    @forelse ($checklist->warnings as $w)
    <a href="{{ url('/admin') }}?tab={{ $w['tab'] }}" class="warn">{{ icon('alert', 14) }} {{ $w['text'] }}</a>
    @empty
    <span class="fine">{{ icon('check', 14) }} Setup is complete. Nothing needs fixing.</span>
    @endforelse
  </div>
</div>

<div class="card">
  <div class="tabs">
    <button class="tab-btn {{ $tab('departments') }}" data-tab="tab-departments" onclick="switchAdminTab(this)">{{ icon('factory', 15) }} 1. Departments</button>
    <button class="tab-btn {{ $tab('positions') }}" data-tab="tab-positions" onclick="switchAdminTab(this)">{{ icon('target', 15) }} 2. Job Positions</button>
    <button class="tab-btn {{ $tab('employee-setup') }}" data-tab="tab-employee-setup" onclick="switchAdminTab(this)">{{ icon('users', 15) }} 3. People</button>
    <button class="tab-btn {{ $tab('training-setup') }}" data-tab="tab-training-setup" onclick="switchAdminTab(this)">{{ icon('graduation', 15) }} Training Setup &amp; Matrix</button>
  </div>

  {{-- ================================================================ 1. DEPARTMENTS --}}
  <div id="tab-departments" class="tab-pane {{ $tab('departments') }}">
    <div class="toolbar">
      <div>
        <h3 style="margin:0;">Departments</h3>
        <div style="color:var(--muted); font-size:13px;">The plant areas people belong to. Add these first, then job positions, then people.</div>
      </div>
      <button type="button" class="btn" onclick="openDepartment()">{{ icon('plus', 15) }} Add department</button>
    </div>

    <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Department</th>
          <th>Code {{ tip('Short code used in employee numbers, for example EMP/CRU/0106.') }}</th>
          <th>Head of department</th>
          <th class="num">Job positions</th>
          <th class="num">Active people</th>
          <th>Status</th>
          <th style="text-align:right">Actions</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($departmentRecords as $d)
        <tr style="{{ $d->is_active ? '' : 'opacity:.6;' }}">
          <td><strong>{{ $d->name }}</strong></td>
          <td><code>{{ $d->code ?: '-' }}</code></td>
          <td>{{ $d->head ?: '-' }}</td>
          <td class="num">{{ $d->position_count }}</td>
          <td class="num">@if ($d->people_count)<a href="{{ url('/') }}?view=all&amp;dept={{ urlencode($d->name) }}">{{ $d->people_count }}</a>@else 0 @endif</td>
          <td><span class="pill {{ $d->is_active ? 'ok' : 'un' }}">{{ $d->is_active ? 'Active' : 'Not in use' }}</span></td>
          <td>
            <div class="btn-row" style="justify-content:flex-end;">
              <button type="button" class="btn sec sm" data-id="{{ $d->id }}" data-name="{{ $d->name }}" data-code="{{ $d->code }}" data-head="{{ $d->head }}"
                      onclick="openDepartment(this)">Edit</button>
              <form method="post" action="{{ url('/admin/departments/active') }}" style="margin:0;">
                @csrf
                <input type="hidden" name="id" value="{{ $d->id }}">
                <input type="hidden" name="active" value="{{ $d->is_active ? '0' : '1' }}">
                <button type="submit" class="btn sec sm">{{ $d->is_active ? 'Deactivate' : 'Reactivate' }}</button>
              </form>
            </div>
          </td>
        </tr>
        @empty
        <tr><td colspan="7" style="text-align:center; padding:28px;">
          No departments yet. <a href="#" onclick="openDepartment(); return false;">Add the first one</a>.
        </td></tr>
        @endforelse
      </tbody>
    </table>
    </div>

    <dialog id="dlg-department" class="dlg">
      <form method="post" action="{{ url('/admin/departments/save') }}">
        @csrf
        <input type="hidden" name="id">
        <h3 data-title>Add department</h3>
        <label>Department name
          <input type="text" name="name" required maxlength="120" placeholder="e.g. Kiln &amp; Clinker Cooler Maintenance">
        </label>
        <div class="grid two">
          <label>Short code {{ tip('2 to 4 letters, used in employee numbers. Leave empty and one is chosen for you.') }}
            <input type="text" name="code" maxlength="6" placeholder="e.g. KLN" style="text-transform:uppercase;">
          </label>
          <label>Head of department (optional)
            <input type="text" name="head" maxlength="120" placeholder="Name">
          </label>
        </div>
        <p class="hint" data-rename-hint hidden>Renaming also updates everyone and every job position in this department.</p>
        <div class="dlg-actions">
          <button type="button" class="btn sec" onclick="this.closest('dialog').close()">Cancel</button>
          <button type="submit" class="btn">{{ icon('check', 15) }} Save department</button>
        </div>
      </form>
    </dialog>
  </div>

  {{-- ================================================================ 2. JOB POSITIONS --}}
  <div id="tab-positions" class="tab-pane {{ $tab('positions') }}">
    <div class="toolbar">
      <div>
        <h3 style="margin:0;">Job positions</h3>
        <div style="color:var(--muted); font-size:13px;">Each position has a required level (0&ndash;5) for every skill. People are assessed against the position they hold.</div>
      </div>
      <button type="button" class="btn" onclick="openPosition()">{{ icon('plus', 15) }} Add job position</button>
    </div>

    <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Job position</th>
          <th>Department</th>
          <th>Required skill levels {{ tip('How many skills have a required level set for this position. Open it to change the levels.') }}</th>
          <th class="num">Active people</th>
          <th style="text-align:right">Actions</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($positionRecords as $p)
        <tr>
          <td><strong>{{ $p->title }}</strong></td>
          <td>{{ $p->department ?: '-' }}</td>
          <td>
            @if ($p->requirement_count)
            <span class="pill ok">{{ $p->requirement_count }} skills set</span>
            @else
            <span class="pill gap">Not set yet</span>
            @endif
          </td>
          <td class="num">{{ $p->people_count }}</td>
          <td>
            <div class="btn-row" style="justify-content:flex-end;">
              <a class="btn sm" href="{{ url('/admin/positions/'.$p->id) }}">{{ icon('target', 14) }} Required levels</a>
              <button type="button" class="btn sec sm" data-id="{{ $p->id }}" data-title="{{ $p->title }}" data-department="{{ $p->department }}"
                      onclick="openPosition(this)">Edit</button>
              @if (! $p->in_use)
              <form method="post" action="{{ url('/admin/positions/delete') }}" style="margin:0;"
                    onsubmit="return confirm('Remove this job position? This cannot be undone.');">
                @csrf
                <input type="hidden" name="id" value="{{ $p->id }}">
                <button type="submit" class="btn sec sm">Remove</button>
              </form>
              @endif
            </div>
          </td>
        </tr>
        @empty
        <tr><td colspan="5" style="text-align:center; padding:28px;">
          No job positions yet. <a href="#" onclick="openPosition(); return false;">Add the first one</a>.
        </td></tr>
        @endforelse
      </tbody>
    </table>
    </div>
    <p class="hint">A position can only be removed when nobody holds it, so assessment history is never lost.</p>

    <dialog id="dlg-position" class="dlg">
      <form method="post" action="{{ url('/admin/positions/save') }}">
        @csrf
        <input type="hidden" name="id">
        <h3 data-title>Add job position</h3>
        <label>Job position title
          <input type="text" name="title" required maxlength="120" placeholder="e.g. Kiln Burner Technician">
        </label>
        <label>Department
          <select name="department" required>
            <option value="">Choose a department&hellip;</option>
            @foreach ($plantDepartments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
          </select>
        </label>
        <label data-copy-row>Start the required levels from {{ tip('Copies the required level of every skill from another position, so you only adjust what differs.') }}
          <select name="copy_from">
            <option value="">Start blank. I will set every level myself</option>
            @foreach ($positionRecords as $p)
            @if ($p->requirement_count)<option value="{{ $p->id }}">Copy from: {{ $p->title }}</option>@endif
            @endforeach
          </select>
        </label>
        <div class="dlg-actions">
          <button type="button" class="btn sec" onclick="this.closest('dialog').close()">Cancel</button>
          <button type="submit" class="btn">{{ icon('check', 15) }} Save job position</button>
        </div>
      </form>
    </dialog>
  </div>

  {{-- ================================================================ 3. PEOPLE --}}
  <div id="tab-employee-setup" class="tab-pane {{ $tab('employee-setup') }}">
    <div class="toolbar">
      <div>
        <h3 style="margin:0;">People</h3>
        <div style="color:var(--muted); font-size:13px;">Everyone tracked in the competency matrix. Staff, contractors and anyone without a Hume account can all be added here.</div>
      </div>
      <div class="btn-row">
        <input type="search" id="people-filter" placeholder="Search name, number or department" oninput="filterRows('people-filter', '.people-row')" style="min-width:240px;">
        <button type="button" class="btn" onclick="openPerson()">{{ icon('plus', 15) }} Add person</button>
      </div>
    </div>

    <div class="table-wrap">
    <table id="people-table">
      <thead>
        <tr>
          <th>Person</th>
          <th>Department</th>
          <th>Job position</th>
          <th>Supervisor {{ tip('This decides whose My Team page the person appears on.') }}</th>
          <th class="num">Exp.</th>
          <th>Status</th>
          <th style="text-align:right">Actions</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($employees as $e)
        @php $parts = preg_split('/\s+/', trim($e->full_name)); @endphp
        <tr class="people-row" data-search="{{ mb_strtolower(implode(' ', [$e->full_name, $e->employee_number, $e->department, $e->position_title, $e->supervisor])) }}"
            style="{{ $e->is_active ? '' : 'opacity:.6;' }}">
          <td>
            <div class="person">
              <span class="avatar">{{ mb_substr($parts[0], 0, 1) }}{{ count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '' }}</span>
              <span>
                @if ($e->is_active)<a href="{{ url('/employee/'.$e->id) }}">{{ $e->full_name }}</a>@else<strong>{{ $e->full_name }}</strong>@endif
                <small>{{ $e->employee_number }}{{ $e->email ? ' · '.$e->email : '' }}</small>
              </span>
            </div>
          </td>
          <td>{{ $e->department }}</td>
          <td>{{ $e->position_title }}</td>
          <td>@if ($e->supervisor){{ $e->supervisor }}@else<span class="pill gap">None set</span>@endif</td>
          <td class="num">{{ $e->years_of_experience ?? '-' }}y</td>
          <td><span class="pill {{ $e->is_active ? 'ok' : 'un' }}">{{ $e->is_active ? 'Active' : 'Not in use' }}</span></td>
          <td>
            <div class="btn-row" style="justify-content:flex-end;">
              <button type="button" class="btn sec sm"
                      data-id="{{ $e->id }}" data-full_name="{{ $e->full_name }}" data-employee_number="{{ $e->employee_number }}"
                      data-email="{{ $e->email }}" data-department="{{ $e->department }}" data-position_id="{{ $e->position_id }}"
                      data-supervisor="{{ $e->supervisor }}" data-join_date="{{ substr((string) $e->join_date, 0, 10) }}"
                      data-years_of_experience="{{ $e->years_of_experience ?? 0 }}" data-is_active="{{ $e->is_active ? '1' : '0' }}"
                      onclick="openPerson(this)">Edit</button>
              <form method="post" action="{{ url('/admin/people/active') }}" style="margin:0;">
                @csrf
                <input type="hidden" name="id" value="{{ $e->id }}">
                <input type="hidden" name="active" value="{{ $e->is_active ? '0' : '1' }}">
                <button type="submit" class="btn sec sm">{{ $e->is_active ? 'Deactivate' : 'Reactivate' }}</button>
              </form>
            </div>
          </td>
        </tr>
        @empty
        <tr><td colspan="7" style="text-align:center; padding:28px;">
          Nobody in the matrix yet. <a href="#" onclick="openPerson(); return false;">Add the first person</a>.
        </td></tr>
        @endforelse
      </tbody>
    </table>
    </div>
    <p class="hint">Deactivate someone when they leave or transfer out. Their assessments and training history are kept.</p>

    <dialog id="dlg-person" class="dlg wide">
      <form method="post" action="{{ url('/admin/people/save') }}">
        @csrf
        <input type="hidden" name="id">
        <input type="hidden" name="is_active" value="1">
        <h3 data-title>Add person</h3>

        <div data-ad-row>
        @if ($directory)
        <label>Fill in from Active Directory (optional) {{ tip('Pick a name to copy their details in. Skip this for contractors or anyone without a Hume account.') }}
          <select id="person-ad" onchange="fillPersonFromDirectory(this)">
            <option value="">Type the details myself</option>
            @foreach ($directory as $u)
            <option value="{{ $u['username'] }}" data-name="{{ $u['name'] }}" data-mail="{{ $u['mail'] }}" data-number="{{ $u['number'] }}" data-department="{{ $u['department'] }}">
              {{ $u['name'] }} ({{ $u['username'] }}){{ $u['in_matrix'] ? ' - already in the matrix' : '' }}
            </option>
            @endforeach
          </select>
        </label>
        @endif
        </div>

        <div class="grid two">
          <label>Full name
            <input type="text" name="full_name" required maxlength="120">
          </label>
          <label>E-mail (optional) {{ tip('Used to link the person to their own sign-in, so they can see their own profile.') }}
            <input type="email" name="email" maxlength="160">
          </label>
          <label>Department
            <select name="department" required onchange="suggestEmployeeNumber()">
              <option value="">Choose a department&hellip;</option>
              @foreach ($plantDepartments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
            </select>
          </label>
          <label>Job position {{ tip('Decides which skills, and at what level, this person is assessed against.') }}
            <select name="position_id" required>
              <option value="">Choose a job position&hellip;</option>
              @foreach (collect($positionRecords)->groupBy('department') as $dept => $group)
              <optgroup label="{{ $dept ?: 'No department' }}">
                @foreach ($group as $p)<option value="{{ $p->id }}">{{ $p->title }}</option>@endforeach
              </optgroup>
              @endforeach
            </select>
          </label>
          <label>Supervisor
            <select name="supervisor" onchange="document.getElementById('supervisor-other').hidden = this.value !== '__other__'">
              <option value="">No supervisor yet</option>
              @foreach ($supervisorOptions as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
              <option value="__other__">Someone else&hellip; (type the name)</option>
            </select>
            <input type="text" name="supervisor_other" id="supervisor-other" hidden maxlength="120" placeholder="Supervisor's full name, as in Active Directory" style="margin-top:6px;">
          </label>
          <label>Employee number {{ tip('Leave empty and the next free number for the department is used.') }}
            <input type="text" name="employee_number" maxlength="40" placeholder="Automatic">
          </label>
          <label>Date joined (optional)
            <input type="date" name="join_date" max="{{ $today }}">
          </label>
          <label>Years of experience
            <input type="number" name="years_of_experience" min="0" max="60" value="0">
          </label>
        </div>
        <div class="dlg-actions">
          <button type="button" class="btn sec" onclick="this.closest('dialog').close()">Cancel</button>
          <button type="submit" class="btn">{{ icon('check', 15) }} Save person</button>
        </div>
      </form>
    </dialog>
  </div>

  {{-- ================================================================ TRAINING SETUP --}}
  <div id="tab-training-setup" class="tab-pane {{ $tab('training-setup') }}">
    <div class="toolbar">
      <div>
        <h3 style="margin:0;">Training</h3>
        <p class="hint" style="margin:2px 0 0;">{{ $count('Scheduled') }} scheduled &middot; {{ $count('In Progress') }} in progress &middot; {{ $count('Completed') }} completed &middot; {{ count($courses) }} courses in the catalog</p>
      </div>
      <button type="button" class="btn sec" onclick="toggleAddCourseForm()">{{ icon('plus', 15) }} Add new course</button>
    </div>

    <div class="panel">
      <h3 style="font-size:14px; margin:0 0 12px; display:flex; align-items:center; gap:8px; color:var(--ink);">{{ icon('clipboard', 15) }} Schedule or record training for a person</h3>
      <form method="post" action="{{ url('/admin/training/assign') }}" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; align-items:end;">
        @csrf
        <div>
          <label style="display:block;">1. Person</label>
          <select name="employee_id" required style="width:100%;">
            <option value="">-- Choose a person --</option>
            @foreach ($activeEmployees as $emp)
            <option value="{{ $emp->id }}">{{ $emp->full_name }} ({{ $emp->employee_number }}) &middot; {{ $emp->department }}</option>
            @endforeach
          </select>
        </div>
        <div>
          <label style="display:block;">2. Course from the catalog</label>
          <select id="schedule-course-select" onchange="onCatalogCourseChosen(this)" style="width:100%;">
            <option value="">-- Pick a course, or type your own --</option>
            @foreach ($courses as $course)
            @if ($course->is_active)
            <option value="{{ $course->title }}" data-provider="{{ $course->provider ?: 'Internal EFLOW Training Academy' }}">[{{ $course->course_code }}] {{ $course->title }} ({{ $course->duration_hours }}h)</option>
            @endif
            @endforeach
          </select>
        </div>
        <div>
          <label style="display:block;">Course title</label>
          <input type="text" id="schedule-title-input" name="title" required maxlength="190" placeholder="e.g. Autonomous Maintenance CIL" style="width:100%;">
        </div>
        <div>
          <label style="display:block;">Training provider</label>
          <input type="text" id="schedule-provider-input" name="provider" maxlength="190" placeholder="e.g. Malaysia TPM Institute" style="width:100%;">
        </div>
        <div>
          <label style="display:block;">Target date</label>
          <input type="date" name="completion_date" value="{{ $today }}" required style="width:100%;">
        </div>
        <div>
          <label style="display:block;">Status</label>
          <select name="status" style="width:100%;">
            @foreach (\App\Services\PlantSetup::TRAINING_STATUSES as $status)<option value="{{ $status }}">{{ $status }}</option>@endforeach
          </select>
        </div>
        <div>
          <label style="display:block;">Review cycle</label>
          <input type="text" name="reassessment_cycle" value="{{ $cycle }}" maxlength="190" style="width:100%;">
        </div>
        <div>
          <input type="hidden" name="redirect_url" value="/admin?tab=training-setup">
          <button type="submit" class="btn" style="width:100%;">{{ icon('check', 15) }} Assign training</button>
        </div>
      </form>
    </div>

    <div id="add-course-container" style="display:none; background:var(--ok-soft); border:1px solid var(--ok-soft); border-radius:8px; padding:16px; margin-bottom:24px;">
      <h3 style="font-size:14px; margin:0 0 10px; color:var(--ok); display:flex; align-items:center; justify-content:space-between;">
        <span>{{ icon('plus', 15) }} Add a course to the catalog</span>
        <button type="button" onclick="toggleAddCourseForm()" style="background:none; border:none; color:var(--ok); font-size:16px; cursor:pointer;">&times;</button>
      </h3>
      <form method="post" action="{{ url('/admin/training/course/save') }}" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px; align-items:end;">
        @csrf
        <div>
          <label style="display:block;">Course code</label>
          <input type="text" name="course_code" required maxlength="60" placeholder="e.g. TRN-KILN-01" style="width:100%;">
        </div>
        <div style="grid-column: span 2;">
          <label style="display:block;">Course title</label>
          <input type="text" name="title" required maxlength="190" placeholder="e.g. Kiln Shell Scanner &amp; Pyrometer Calibration" style="width:100%;">
        </div>
        <div>
          <label style="display:block;">Linked skill</label>
          <select name="competency_id" style="width:100%;">
            <option value="">-- General / several skills --</option>
            @foreach ($competencies as $comp)<option value="{{ $comp->id }}">[{{ $comp->code }}] {{ $comp->name }}</option>@endforeach
          </select>
        </div>
        <div>
          <label style="display:block;">Department</label>
          <select name="department" style="width:100%;">
            <option value="">All departments</option>
            @foreach ($plantDepartments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
          </select>
        </div>
        <div>
          <label style="display:block;">Provider</label>
          <input type="text" name="provider" maxlength="190" placeholder="e.g. FLSmidth / Internal Academy" style="width:100%;">
        </div>
        <div>
          <label style="display:block;">Duration (hours)</label>
          <input type="number" name="duration_hours" value="16" min="1" max="120" style="width:100%;">
        </div>
        <div>
          <button type="submit" class="btn" style="background:var(--ok); width:100%;">Save course</button>
        </div>
      </form>
    </div>

    <details class="more guide">
      <summary>Course catalog ({{ count($courses) }} courses)</summary>
      <div style="margin:12px 0 28px;">
        <div style="display:flex; justify-content:flex-end; margin-bottom:10px;">
          <input type="text" id="catalog-search" oninput="filterRows('catalog-search', '.catalog-row')" placeholder="Search courses, codes, skills..." style="width:260px;">
        </div>
        <div style="overflow-x:auto; border:1px solid var(--line); border-radius:6px;">
          <table class="grid-table" id="catalog-table" style="margin:0; width:100%;">
            <thead>
              <tr style="background:var(--surface-3);">
                <th style="{{ $th }} width:110px;">Code</th><th style="{{ $th }}">Course</th><th style="{{ $th }}">Skill</th>
                <th style="{{ $th }}">Department</th><th style="{{ $th }}">Provider</th><th style="{{ $th }} width:70px; text-align:center;">Duration</th>
                <th style="{{ $th }} width:80px; text-align:center;">Status</th><th style="{{ $th }} width:70px; text-align:center;">Action</th>
              </tr>
            </thead>
            <tbody>
              @foreach ($courses as $course)
              <tr class="catalog-row" data-search="{{ mb_strtolower(implode(' ', [$course->course_code, $course->title, $course->competency_name, $course->department, $course->provider])) }}">
                <td style="padding:8px 12px; font-family:monospace; font-weight:700; color:var(--brand); font-size:12px;">{{ $course->course_code }}</td>
                <td style="padding:8px 12px; font-weight:600; font-size:12.5px; color:var(--ink);">{{ $course->title }}</td>
                <td style="padding:8px 12px; font-size:12px; color:var(--muted);">
                  @if ($course->competency_name)
                  <span class="pill" style="background:var(--accent-soft); color:var(--accent); border:1px solid var(--accent-line); font-size:11px;">{{ $course->competency_name }}</span>
                  @else
                  <span style="color:var(--line-strong); font-style:italic; font-size:11px;">Several skills</span>
                  @endif
                </td>
                <td style="padding:8px 12px; font-size:12px;">{{ $course->department ?: 'All departments' }}</td>
                <td style="padding:8px 12px; font-size:12px; color:var(--ink);">{{ $course->provider ?: 'Internal' }}</td>
                <td style="padding:8px 12px; font-size:12px; text-align:center;">{{ $course->duration_hours }}h</td>
                <td style="padding:8px 12px; text-align:center;"><span class="pill {{ $course->is_active ? 'ok' : 'gap' }}" style="font-size:10px;">{{ $course->is_active ? 'Active' : 'Inactive' }}</span></td>
                <td style="padding:8px 12px; text-align:center;">
                  @if ($course->is_active)
                  <form method="post" action="{{ url('/admin/training/course/delete') }}" style="margin:0;" data-confirm="Deactivate course {{ $course->course_code }}?" onsubmit="return confirm(this.dataset.confirm);">
                    @csrf
                    <input type="hidden" name="course_id" value="{{ $course->id }}">
                    <button type="submit" style="background:none; border:none; color:var(--bad); cursor:pointer; text-decoration:underline;">Deactivate</button>
                  </form>
                  @endif
                </td>
              </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    </details>

    <div>
      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:10px;">
        <h3 style="font-size:14px; margin:0; display:flex; align-items:center; gap:6px;">{{ icon('clipboard', 15) }} Training log ({{ count($records) }} records)</h3>
        <input type="text" id="log-search" oninput="filterRows('log-search', '.log-row')" placeholder="Filter by person, title, status..." style="width:260px;">
      </div>
      <div style="overflow-x:auto; border:1px solid var(--line); border-radius:6px;">
        <table class="grid-table" id="log-table" style="margin:0; width:100%;">
          <thead>
            <tr style="background:var(--surface-3);">
              <th style="{{ $th }}">Person</th><th style="{{ $th }}">Department</th><th style="{{ $th }}">Course &amp; provider</th>
              <th style="{{ $th }} width:110px;">Target date</th><th style="{{ $th }} width:120px;">Review cycle</th>
              <th style="{{ $th }} width:110px; text-align:center;">Status</th><th style="{{ $th }} width:160px; text-align:center;">Update status</th>
            </tr>
          </thead>
          <tbody>
            @forelse ($records as $rec)
            <tr class="log-row" data-search="{{ mb_strtolower(implode(' ', [$rec->employee_name, $rec->employee_number, $rec->department, $rec->title, $rec->status, $rec->provider])) }}">
              <td style="padding:8px 12px;">
                <a href="{{ url('/employee/'.$rec->employee_id) }}" style="color:var(--brand); text-decoration:none;">{{ $rec->employee_name }}</a>
                <div style="font-size:11px; color:var(--muted);">{{ $rec->employee_number ?: $rec->employee_id }}</div>
              </td>
              <td style="padding:8px 12px; font-size:12px;">{{ $rec->department }}</td>
              <td style="padding:8px 12px;">
                <div style="font-weight:600; font-size:12.5px; color:var(--ink);">{{ $rec->title }}</div>
                <div style="font-size:11px; color:var(--muted);">{{ $rec->provider ?: 'Internal' }}</div>
              </td>
              <td style="padding:8px 12px; font-size:12px; font-family:monospace;">{{ $rec->completion_date }}</td>
              <td style="padding:8px 12px; font-size:11.5px; color:var(--muted);">{{ $rec->reassessment_cycle ?: '--' }}</td>
              <td style="padding:8px 12px; text-align:center;">
                @if ($rec->status === 'Completed')
                <span class="pill ok" style="font-size:10.5px;">Completed</span>
                @elseif ($rec->status === 'In Progress')
                <span class="pill" style="background:var(--accent-soft); color:var(--accent); border:1px solid var(--accent-line); font-size:10.5px;">In Progress</span>
                @else
                <span class="pill" style="background:var(--warn-soft); color:var(--warn); border:1px solid var(--warn-line); font-size:10.5px;">Scheduled</span>
                @endif
              </td>
              <td style="padding:8px 12px; text-align:center;">
                <form method="post" action="{{ url('/admin/training/record/status') }}" style="margin:0; display:inline-flex; gap:4px; align-items:center;">
                  @csrf
                  <input type="hidden" name="record_id" value="{{ $rec->id }}">
                  <input type="hidden" name="redirect_url" value="/admin?tab=training-setup">
                  <select name="status" aria-label="Status of {{ $rec->title }}">
                    @foreach (\App\Services\PlantSetup::TRAINING_STATUSES as $status)<option value="{{ $status }}" @selected($rec->status === $status)>{{ $status }}</option>@endforeach
                  </select>
                  <button type="submit" class="btn">Save</button>
                </form>
              </td>
            </tr>
            @empty
            <tr><td colspan="7" style="text-align:center; padding:28px;">No training has been scheduled or recorded yet.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
@endsection

@push('scripts')
<script>
const NEXT_NUMBER_URL = {{ Js::from(url('/admin/people/next-number')) }};

function fillDialog(dialogId, source, addTitle, editTitle) {
  const dialog = document.getElementById(dialogId);
  const form = dialog.querySelector('form');
  form.reset();
  form.elements['id'].value = '';
  const editing = !!(source && source.dataset && source.dataset.id);
  if (editing) {
    Object.entries(source.dataset).forEach(([key, value]) => {
      const field = form.elements[key];
      if (!field) return;
      if (field.tagName === 'SELECT' && ![...field.options].some(o => o.value === value) && value) {
        field.add(new Option(value, value));
      }
      field.value = value;
    });
  }
  dialog.querySelector('[data-title]').textContent = editing ? editTitle : addTitle;
  dialog.showModal();
  return { dialog, form, editing };
}

function openDepartment(source) {
  const { dialog, editing } = fillDialog('dlg-department', source, 'Add department', 'Edit department');
  dialog.querySelector('[data-rename-hint]').hidden = !editing;
}

function openPosition(source) {
  const { dialog, editing } = fillDialog('dlg-position', source, 'Add job position', 'Edit job position');
  dialog.querySelector('[data-copy-row]').hidden = editing;
}

function openPerson(source) {
  const { dialog, form, editing } = fillDialog('dlg-person', source, 'Add person', 'Edit person');
  dialog.querySelector('[data-ad-row]').hidden = editing;
  if (!editing) form.elements['is_active'].value = '1';
  const other = document.getElementById('supervisor-other');
  other.hidden = true;
  if (editing) {
    // a supervisor name that is not in the list goes into the free-text box
    const wanted = source.dataset.supervisor || '';
    const select = form.elements['supervisor'];
    if (wanted && select.value !== wanted) {
      select.value = '__other__';
      other.hidden = false;
      other.value = wanted;
    }
  }
}

function fillPersonFromDirectory(select) {
  const option = select.selectedOptions[0];
  const form = select.closest('form');
  if (!option || !option.value) return;
  form.elements['full_name'].value = option.dataset.name || '';
  form.elements['email'].value = option.dataset.mail || '';
  form.elements['employee_number'].value = option.dataset.number || '';
  const dept = form.elements['department'];
  if ([...dept.options].some(o => o.value === option.dataset.department)) dept.value = option.dataset.department;
}

function suggestEmployeeNumber() {
  const form = document.querySelector('#dlg-person form');
  if (form.elements['id'].value) return;            // keep the number when editing
  const field = form.elements['employee_number'];
  const dept = form.elements['department'].value;
  if (!dept || (field.value && !field.dataset.auto)) return;
  fetch(NEXT_NUMBER_URL + '?department=' + encodeURIComponent(dept), { headers: { 'Accept': 'application/json' } })
    .then(r => r.json())
    .then(d => { field.value = d.employeeNumber; field.dataset.auto = '1'; })
    .catch(() => {});
}
document.addEventListener('input', e => {
  if (e.target.name === 'employee_number') delete e.target.dataset.auto;
});

function filterRows(inputId, rowSelector) {
  const q = document.getElementById(inputId).value.trim().toLowerCase();
  document.querySelectorAll(rowSelector).forEach(row => {
    row.style.display = !q || (row.dataset.search || '').includes(q) ? '' : 'none';
  });
}

function switchAdminTab(button) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));
  button.classList.add('active');
  document.getElementById(button.dataset.tab).classList.add('active');
}

function onCatalogCourseChosen(select) {
  const option = select.selectedOptions[0];
  if (!option || !option.value) return;
  document.getElementById('schedule-title-input').value = option.value;
  if (option.dataset.provider) document.getElementById('schedule-provider-input').value = option.dataset.provider;
}

function toggleAddCourseForm() {
  const box = document.getElementById('add-course-container');
  box.style.display = (box.style.display === 'none' || box.style.display === '') ? 'block' : 'none';
}
</script>
@endpush
