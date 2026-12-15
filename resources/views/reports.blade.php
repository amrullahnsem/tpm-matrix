@extends('layouts.app')
@section('title', 'Reports · Hume TPM Competency')

@section('content')
@php
  $cards = [
      ['individual', '1. Individual Competency Report', 'includes spider chart', 'employee'],
      ['department', '2. Department Competency Report', '', 'department'],
      ['gap', '3. Competency Gap Report', 'staff below requirement', 'scope'],
      ['training', '4. Training Needs Report', 'grouped into a training plan', 'scope'],
      ['progress', '5. Competency Progress Report', 'improvement over time', 'employee'],
  ];
@endphp
<h2>Reports &amp; Exports</h2>
<p class="note">
  Every report is generated on demand and downloadable as <strong>PDF</strong> and
  <strong>Excel</strong>. Choose a scope, then pick a format.
</p>

@foreach ($cards as [$kind, $title, $tag, $pick])
<div class="card">
  <h3 style="margin-top:0">{{ $title }} @if ($tag)<span class="tag">{{ $tag }}</span>@endif</h3>
  <form method="get" action="{{ url('/reports/'.$kind.'/download') }}" class="grid three">
    @if ($pick === 'employee')
    <label>Employee<br><select name="employee" required>
      @foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->employee_number }} &mdash; {{ $e->full_name }}</option>@endforeach
    </select></label>
    @else
    <label>Department<br><select name="department" @required($pick === 'department')>
      @if ($pick === 'scope')<option value="">All departments</option>@endif
      @foreach ($departments as $d)<option value="{{ $d }}">{{ $d }}</option>@endforeach
    </select></label>
    @endif
    <label>&nbsp;<button class="btn" type="submit" name="fmt" value="pdf">{{ icon('download', 14) }} Download PDF</button></label>
    <label>&nbsp;<button class="btn sec" type="submit" name="fmt" value="xlsx">{{ icon('report', 14) }} Download Excel</button></label>
  </form>
</div>
@endforeach

<p style="margin-top:20px"><a href="{{ url('/') }}">&#8592; Back to employees</a> &middot; generated {{ $today }}</p>
@endsection
