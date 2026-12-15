@extends('layouts.app')
@section('title', 'One Point Lessons (OPL) · Hume Cement Gopeng Works')

@section('content')
@php
  $isAdmin = tpm_role() === 'admin';
  $ofType = fn (string $type) => count(array_filter($allOpls, fn ($o) => $o->opl_type === $type));
  $colour = fn ($o) => $o->opl_type === 'Trouble Case' ? 'bad' : ($o->opl_type === 'Improvement Case' ? 'ok' : 'accent');
  $label = 'font-size:11.5px; font-weight:600; color:var(--muted); display:block; margin-bottom:4px;';
  $input = 'width:100%; padding:7px 10px; font-size:12px; border:1px solid var(--line); border-radius:4px;';
@endphp

@if ($message)
<div class="alert success" style="margin-bottom:16px;">
  <span><strong>Notice:</strong> {{ $message }}</span>
  <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
</div>
@endif
@if ($error)<div class="alert error"><span><strong>Error:</strong> {{ $error }}</span></div>@endif

<div class="hero" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px;">
  <div style="position:relative;">
    <span class="eyebrow">{{ icon('book', 14) }} Hume Cement Sdn Bhd &middot; Gopeng Works</span>
    <h1>One Point Lessons (OPL) &amp; Visual SOPs</h1>
    <div style="font-size:13.5px; color:#c3cad1; max-width:720px; line-height:1.5;">
      Standard visual maintenance sheets, safe work procedures, and quick equipment operating lessons across Hume Gopeng Plant machinery. Directly linked to the {{ count($competencies) }} TPM maintenance competencies.
    </div>
  </div>
  @if ($isAdmin)
  <div>
    <button type="button" class="btn" onclick="toggleAddOplForm()" style="position:relative;">{{ icon('plus', 15) }} Create New OPL Lesson</button>
  </div>
  @endif
</div>

<div class="grid four" style="margin-bottom:22px;">
  <div class="kpi-card" style="border-top:3px solid var(--brand); padding:14px;">
    <div class="kpi-label">Total Visual OPLs</div>
    <div class="kpi-value" style="font-size:22px; color:var(--brand); margin:4px 0;">{{ count($allOpls) }}</div>
    <div class="kpi-desc">Gopeng Plant Library</div>
  </div>
  <div class="kpi-card" style="border-top:3px solid var(--accent); padding:14px;">
    <div class="kpi-label">Basic Knowledge</div>
    <div class="kpi-value" style="font-size:22px; color:var(--accent); margin:4px 0;">{{ $ofType('Basic Knowledge') }}</div>
    <div class="kpi-desc">Core Equipment SOPs</div>
  </div>
  <div class="kpi-card" style="border-top:3px solid var(--bad); padding:14px;">
    <div class="kpi-label">Trouble Cases</div>
    <div class="kpi-value" style="font-size:22px; color:var(--bad); margin:4px 0;">{{ $ofType('Trouble Case') }}</div>
    <div class="kpi-desc">Breakdown Prevention &amp; LOTO</div>
  </div>
  <div class="kpi-card" style="border-top:3px solid var(--ok); padding:14px;">
    <div class="kpi-label">Improvement Cases</div>
    <div class="kpi-value" style="font-size:22px; color:var(--ok); margin:4px 0;">{{ $ofType('Improvement Case') }}</div>
    <div class="kpi-desc">Kaizen &amp; Operator Care</div>
  </div>
</div>

@if ($isAdmin)
<div id="add-opl-box" class="card" style="display:none; background:var(--surface-2); border:2px dashed var(--accent-line); border-radius:8px; padding:18px; margin-bottom:24px;">
  <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
    <h3 style="margin:0; font-size:15px; color:var(--brand); display:flex; align-items:center; gap:8px;">{{ icon('plus', 15) }} Publish New One Point Lesson (OPL)</h3>
    <button type="button" onclick="toggleAddOplForm()" style="background:none; border:none; font-size:18px; color:var(--muted); cursor:pointer;">&times;</button>
  </div>
  <form method="post" action="{{ url('/admin/opl/save') }}">
    @csrf
    <input type="hidden" name="redirect_url" value="/opl">
    <div class="grid three" style="margin-bottom:12px;">
      <div>
        <label style="{{ $label }}">OPL Number (Unique)</label>
        <input type="text" name="opl_number" required placeholder="e.g. OPL-M-008" style="{{ $input }}">
      </div>
      <div>
        <label style="{{ $label }}">OPL Classification</label>
        <select name="opl_type" required style="{{ $input }} background:#fff;">
          <option value="Basic Knowledge">Basic Knowledge (Fundamental Operation / SOP)</option>
          <option value="Trouble Case">Trouble Case (Preventing Recurrent Breakdown / LOTO)</option>
          <option value="Improvement Case">Improvement Case (Kaizen / Operator Care)</option>
        </select>
      </div>
      <div>
        <label style="{{ $label }}">Visual Icon</label>
        <select name="icon" style="{{ $input }} background:#fff;">
          <option value="🔧">🔧 Mechanical / Overhaul</option>
          <option value="⚡">⚡ Electrical / Substation</option>
          <option value="🛡️">🛡️ Safety / LOTO Procedure</option>
          <option value="🛢️">🛢️ Lubrication / Tribology</option>
          <option value="🔄">🔄 Conveyor / Material Handling</option>
          <option value="🔍">🔍 Vibration / Acoustic Condition</option>
          <option value="🏷️">🏷️ 5S Defect Tagging</option>
        </select>
      </div>
    </div>

    <div class="grid two" style="margin-bottom:12px;">
      <div>
        <label style="{{ $label }}">Lesson Title</label>
        <input type="text" name="title" required placeholder="e.g. Vertical Roller Mill Hydraulic Drive Inspection" style="{{ $input }}">
      </div>
      <div>
        <label style="{{ $label }}">Target Machine / Equipment Name</label>
        <input type="text" name="equipment_name" placeholder="e.g. Rotary Kiln #1 or VRM Raw Mill 02-VR-01" style="{{ $input }}">
      </div>
    </div>

    <div class="grid three" style="margin-bottom:12px;">
      <div>
        <label style="{{ $label }}">Mapped TPM Competency</label>
        <select name="competency_id" style="{{ $input }} background:#fff;">
          <option value="">-- General Plant Standard --</option>
          @foreach ($competencies as $comp)
          <option value="{{ $comp->id }}">[{{ $comp->code }}] {{ $comp->name }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label style="{{ $label }}">Plant Department</label>
        <select name="department" style="{{ $input }} background:#fff;">
          <option value="">All Gopeng Departments</option>
          @foreach ($departments as $d)
          <option value="{{ $d }}">{{ $d }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label style="{{ $label }}">Author / Specialist</label>
        <input type="text" name="author_name" placeholder="e.g. Lead Mechanical Engineer" style="{{ $input }}">
      </div>
    </div>

    <div style="margin-bottom:12px;">
      <label style="{{ $label }}">Step-by-Step Maintenance Procedures / Core Points</label>
      <textarea name="summary_points" rows="4" required placeholder="Numbered steps:&#10;1. Isolate main drive breaker...&#10;2. Measure clearance using feeler gauge...&#10;3. Record readings in CMMS logbook..." style="width:100%; padding:8px 10px; font-size:12px; border:1px solid var(--line); border-radius:4px;"></textarea>
    </div>

    <div style="margin-bottom:14px;">
      <label style="font-size:11.5px; font-weight:600; color:var(--bad); display:block; margin-bottom:4px;">Safety Precautions &amp; Zero Energy State (LOTO / PPE)</label>
      <textarea name="safety_precautions" rows="2" placeholder="Required PPE, Lock-out Tag-out zero-energy verification, temperature/pressure release warnings..." style="width:100%; padding:8px 10px; font-size:12px; border:1px solid var(--bad-line); border-radius:4px; background:var(--bad-soft);"></textarea>
    </div>

    <button type="submit" class="btn" style="padding:9px 18px; font-size:13px; font-weight:600;">✓ Save &amp; Publish One Point Lesson</button>
  </form>
</div>
@endif

<div class="card" style="margin-bottom:20px; padding:12px 18px;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
      <span style="font-size:12px; font-weight:700; color:var(--ink);">Filter:</span>
      <a href="{{ url('/opl') }}" class="pill {{ $selectedDept === '' ? 'ok' : '' }}" style="text-decoration:none;">All ({{ count($allOpls) }})</a>
      @foreach ($departments as $d)
      <a href="{{ url('/opl') }}?dept={{ urlencode($d) }}" class="pill {{ $selectedDept === $d ? 'ok' : '' }}" style="text-decoration:none;">{{ $d }}</a>
      @endforeach
    </div>
    <div>
      <input type="text" id="opl-search-box" onkeyup="filterOplCards()" placeholder="Search title, equipment, OPL#..." style="padding:6px 12px; font-size:12px; border:1px solid var(--line); border-radius:4px; width:260px;">
    </div>
  </div>
</div>

<div class="grid two" id="opl-grid" style="gap:18px;">
  @forelse ($opls as $opl)
  @php $c = $colour($opl); @endphp
  <div class="card opl-card" data-search="{{ mb_strtolower(implode(' ', [$opl->opl_number, $opl->title, $opl->equipment_name, $opl->department, $opl->opl_type, $opl->competency_name])) }}" style="margin-bottom:0; display:flex; flex-direction:column; justify-content:space-between; border-left:4px solid var(--{{ $c }});">
    <div>
      <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:8px; gap:8px;">
        <div style="display:flex; align-items:center; gap:8px;">
          <span style="font-size:20px;">{{ $opl->icon }}</span>
          <div>
            <span style="font-family:monospace; font-weight:800; color:var(--brand); font-size:12px; background:var(--accent-soft); padding:2px 6px; border-radius:4px; border:1px solid var(--accent-line);">{{ $opl->opl_number }}</span>
            <span style="font-size:11px; color:var(--muted); margin-left:6px;">{{ $opl->department ?: 'All Departments' }}</span>
          </div>
        </div>
        <div>
          <span class="pill" style="background:var(--{{ $c }}-soft); color:var(--{{ $c }}); border:1px solid var(--{{ $c }}-line); font-size:10.5px;">{{ icon($c === 'bad' ? 'alert' : ($c === 'ok' ? 'flame' : 'book'), 12) }} {{ $opl->opl_type }}</span>
        </div>
      </div>

      <h3 style="margin:6px 0 4px; font-size:15px; font-weight:700; color:var(--ink); line-height:1.4;">
        <a href="{{ url('/opl/'.$opl->id) }}" style="text-decoration:none; color:inherit;">{{ $opl->title }}</a>
      </h3>
      @if ($opl->equipment_name)
      <div style="font-size:12px; color:var(--brand); font-weight:600; margin-bottom:8px;">{{ icon('settings', 12) }} Machine: {{ $opl->equipment_name }}</div>
      @endif

      @if ($opl->competency_name)
      <div style="margin-bottom:10px;"><span class="tag" style="font-size:11px;">TPM Skill: {{ $opl->competency_name }}</span></div>
      @endif

      <div style="background:var(--surface-2); border:1px solid var(--line); border-radius:6px; padding:10px 12px; font-size:12px; color:var(--ink-2); line-height:1.5; white-space:pre-line; margin-bottom:10px;">{{ $opl->summary_points }}</div>

      @if ($opl->safety_precautions)
      <div style="background:var(--warn-soft); border:1px solid var(--warn-line); border-radius:6px; padding:8px 12px; font-size:11.5px; color:var(--warn); line-height:1.4; display:flex; align-items:flex-start; gap:6px; margin-bottom:12px;">
        <span style="color:var(--bad);">{{ icon('alert', 14) }}</span>
        <div><strong>Safety &amp; LOTO:</strong> {{ $opl->safety_precautions }}</div>
      </div>
      @endif
    </div>

    <div style="display:flex; justify-content:space-between; align-items:center; padding-top:10px; border-top:1px solid var(--line); margin-top:8px; font-size:11.5px; color:var(--muted);">
      <div>Author: <strong>{{ $opl->author_name ?: 'Hume Maintenance' }}</strong></div>
      <div style="display:flex; gap:8px;">
        <a href="{{ url('/opl/'.$opl->id) }}" class="btn sec" style="padding:4px 9px; font-size:11px; text-decoration:none;" target="_blank">{{ icon('report', 14) }} Printable Sheet</a>
        @if ($isAdmin)
        <form method="post" action="{{ url('/admin/opl/delete') }}" style="margin:0;" data-confirm="Deactivate {{ $opl->opl_number }}?" onsubmit="return confirm(this.dataset.confirm);">
          @csrf
          <input type="hidden" name="opl_id" value="{{ $opl->id }}">
          <button type="submit" style="background:none; border:none; color:var(--bad); font-size:11px; cursor:pointer; text-decoration:underline;">Deactivate</button>
        </form>
        @endif
      </div>
    </div>
  </div>
  @empty
  <div class="card" style="grid-column:span 2; text-align:center; padding:32px;">
    <div style="color:var(--brand); margin-bottom:8px;">{{ icon('book', 34) }}</div>
    <div style="font-weight:700; color:var(--ink);">No One Point Lessons found matching the filter.</div>
    <div style="color:var(--muted); font-size:12px; margin-top:4px;">Try selecting another department{{ $isAdmin ? " or click 'Create New OPL Lesson' to add one" : '' }}.</div>
  </div>
  @endforelse
</div>
@endsection

@push('scripts')
<script>
function toggleAddOplForm() {
  const box = document.getElementById('add-opl-box');
  if (box) {
    box.style.display = (box.style.display === 'none' || box.style.display === '') ? 'block' : 'none';
    if (box.style.display === 'block') {
      box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }
}

function filterOplCards() {
  const query = (document.getElementById('opl-search-box').value || '').toLowerCase();
  document.querySelectorAll('.opl-card').forEach(card => {
    const text = (card.getAttribute('data-search') || '').toLowerCase();
    card.style.display = text.includes(query) ? 'flex' : 'none';
  });
}
</script>
@endpush
