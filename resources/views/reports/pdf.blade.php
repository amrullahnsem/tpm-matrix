<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $report['stem'] }}</title>
<style>
  @@page { size: A4 landscape; margin: 14mm 15mm 16mm 15mm; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #111; }
  h1 { font-size: 18pt; text-align: center; margin: 0 0 3pt; }
  h2 { font-size: 12pt; margin: 12pt 0 6pt; page-break-after: avoid; }
  .sub { font-size: 8pt; color: #555; margin: 0 0 10pt; }
  .note { font-size: 8pt; color: #555; margin: 4pt 0 8pt; }
  table { border-collapse: collapse; margin: 0 0 8pt; }
  th, td { border: 0.25pt solid #BFC9D0; padding: 3pt 4pt; font-size: 8pt; vertical-align: middle; text-align: left; word-wrap: break-word; }
  th { background: #1F4E79; color: #fff; font-weight: bold; }
  tr.alt td { background: #F4F7F9; }
  tr { page-break-inside: avoid; }
  .chart { text-align: center; }
  .chart img { width: 150mm; height: 150mm; }
  .break { page-break-before: always; }
  .foot { position: fixed; bottom: -11mm; left: 0; right: 0; height: 8mm; font-size: 7pt; color: #666; }
  .foot .left { position: absolute; left: 0; top: 0; }
  .foot .right { position: absolute; right: 0; top: 0; }
  .foot .mid { position: absolute; left: 0; right: 0; top: 4mm; text-align: center; }
  .page:after { content: counter(page); }
</style>
</head>
<body>
<div class="foot">
  <span class="left">Hume Cement Sdn Bhd (Gopeng Plant) - TPM Competency Matrix</span>
  <span class="right">Page <span class="page"></span></span>
  <span class="mid">{{ $today }}</span>
</div>

<h1>{{ $report['title'] }}</h1>
<p class="sub">{{ $report['subtitle'] }}</p>

@foreach ($report['parts'] as $part)
@isset($part['heading'])
<h2 class="{{ empty($part['new_page']) ? '' : 'break' }}">{{ $part['heading'] }}</h2>
@endisset
@isset($part['note'])
<p class="note">{{ $part['note'] }}</p>
@endisset
@isset($part['chart'])
<div class="chart"><img src="data:image/svg+xml;base64,{{ base64_encode($part['chart']) }}" alt="Competency spider chart"></div>
@endisset
@isset($part['table'])
@php [$headers, $rows, $widths] = $part['table']; @endphp
<table style="width: {{ array_sum($widths) }}mm;">
  <thead><tr>@foreach ($headers as $i => $h)<th style="width: {{ $widths[$i] }}mm;">{{ $h }}</th>@endforeach</tr></thead>
  <tbody>
    @forelse ($rows as $row)
    <tr class="{{ $loop->even ? 'alt' : '' }}">@foreach (array_values($row) as $i => $cell)<td style="width: {{ $widths[$i] }}mm;">{{ $cell }}</td>@endforeach</tr>
    @empty
    <tr>@foreach ($headers as $h)<td>-</td>@endforeach</tr>
    @endforelse
  </tbody>
</table>
@endisset
@endforeach
</body>
</html>
