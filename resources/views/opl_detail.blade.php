<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>{{ $opl->opl_number }} &middot; {{ $opl->title }} | Hume Cement Gopeng Works</title>
  <style>
    @@page { size: A4 portrait; margin: 15mm; }
    * { box-sizing: border-box; }
    body {
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      margin: 0;
      padding: 24px;
      background: #f1f5f9;
      color: #1e293b;
    }
    .sheet {
      max-width: 820px;
      margin: 0 auto;
      background: #fff;
      border: 2px solid #0f172a;
      border-radius: 4px;
      padding: 24px 28px;
      box-shadow: 0 4px 14px rgba(0,0,0,0.1);
    }
    .header-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 16px;
    }
    .header-table td {
      border: 1px solid #334155;
      padding: 6px 10px;
      font-size: 12px;
      vertical-align: middle;
    }
    .brand-cell {
      background: #1d242c; border-bottom: 3px solid #e8590c;
      color: #fff;
      font-weight: 700;
      text-align: center;
      width: 25%;
    }
    .title-cell {
      text-align: center;
      font-size: 15px;
      font-weight: 800;
      background: #f8fafc;
      color: #0f172a;
    }
    .type-badge {
      display: inline-block;
      padding: 3px 8px;
      border-radius: 3px;
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
    }
    .type-basic { background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
    .type-trouble { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .type-improve { background: #dcfce7; color: #166534; border: 1px solid #86efac; }

    .section-title {
      font-size: 13px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #0f172a;
      background: #e2e8f0;
      padding: 6px 10px;
      border-left: 4px solid #e8590c;
      margin: 16px 0 8px;
    }
    .content-box {
      border: 1px solid #cbd5e1;
      border-radius: 4px;
      padding: 14px 16px;
      font-size: 13px;
      line-height: 1.6;
      white-space: pre-line;
      background: #fafafa;
    }
    .safety-alert {
      border: 2px solid #dc2626;
      background: #fef2f2;
      border-radius: 4px;
      padding: 12px 14px;
      font-size: 12.5px;
      color: #991b1b;
      line-height: 1.5;
      margin-top: 14px;
    }
    .signoff-table {
      width: 100%;
      border-collapse: collapse;
      margin-top: 20px;
    }
    .signoff-table th, .signoff-table td {
      border: 1px solid #64748b;
      padding: 6px 10px;
      font-size: 11px;
      text-align: center;
    }
    .signoff-table th { background: #f1f5f9; font-weight: 700; }
    .action-bar {
      max-width: 820px;
      margin: 0 auto 16px;
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    .print-btn {
      background: #e8590c;
      color: #fff;
      border: none;
      padding: 8px 16px;
      font-size: 12.5px;
      font-weight: 700;
      border-radius: 4px;
      cursor: pointer;
    }
    .print-btn:hover { background: #c2410c; }
    .back-link { color: #475569; text-decoration: none; font-size: 12.5px; }

    @@media print {
      body { background: #fff; padding: 0; }
      .sheet { box-shadow: none; border: 2px solid #000; padding: 10px 14px; width: 100%; }
      .action-bar { display: none !important; }
    }
  </style>
</head>
<body>

<div class="action-bar">
  <a href="{{ url('/opl') }}" class="back-link">&larr; Back to One Point Lessons Portal</a>
  <button class="print-btn" onclick="window.print()">🖨️ Print 1-Page SOP Sheet (A4)</button>
</div>

<div class="sheet">
  <!-- Standard TPM Header Grid -->
  <table class="header-table">
    <tr>
      <td rowspan="2" class="brand-cell">
        <div style="font-size:16px;">🏭</div>
        <div style="font-size:11px; letter-spacing:0.5px;">HUME CEMENT</div>
        <div style="font-size:9.5px; opacity:0.85;">GOPENG WORKS</div>
      </td>
      <td colspan="2" class="title-cell">
        ONE POINT LESSON (OPL) &middot; VISUAL STANDARD
      </td>
      <td style="width:25%;">
        <strong>OPL No:</strong> <span style="font-family:monospace; font-weight:700;">{{ $opl->opl_number }}</span>
      </td>
    </tr>
    <tr>
      <td colspan="2">
        <strong>Title:</strong> <span style="font-size:13px; font-weight:700;">{{ $opl->title }}</span>
      </td>
      <td>
        <strong>Category:</strong>
        @if ($opl->opl_type === 'Trouble Case')
          <span class="type-badge type-trouble">Trouble Case</span>
        @elseif ($opl->opl_type === 'Improvement Case')
          <span class="type-badge type-improve">Improvement</span>
        @else
          <span class="type-badge type-basic">Basic Knowledge</span>
        @endif
      </td>
    </tr>
    <tr>
      <td><strong>Department:</strong><br>{{ $opl->department ?: 'All Departments' }}</td>
      <td><strong>Equipment / Asset:</strong><br>{{ $opl->equipment_name ?: 'General Plant Asset' }}</td>
      <td><strong>TPM Competency:</strong><br>{{ $opl->competency_name ?: 'Foundational Maintenance' }}</td>
      <td><strong>Author / Trainer:</strong><br>{{ $opl->author_name ?: 'Maintenance Supervisor' }}</td>
    </tr>
  </table>

  <!-- Step-by-Step Maintenance Procedures -->
  <div class="section-title">
    1. Standard Operating Procedures &amp; Key Maintenance Points
  </div>
  <div class="content-box">{{ $opl->summary_points }}</div>

  <!-- Safety & Zero Energy State (LOTO) -->
  @if ($opl->safety_precautions)
  <div class="safety-alert">
    <div style="font-weight:800; text-transform:uppercase; margin-bottom:4px; display:flex; align-items:center; gap:6px;">
      <span>⚠️</span> Critical Safety Hazards &amp; LOTO Verification:
    </div>
    <div>{{ $opl->safety_precautions }}</div>
  </div>
  @endif

  <!-- Technician Briefing Sign-off Table -->
  <div class="section-title" style="margin-top:20px;">
    2. Workforce Training &amp; Briefing Sign-Off Record
  </div>
  <table class="signoff-table">
    <thead>
      <tr>
        <th style="width:25%;">Technician / Operator Name</th>
        <th style="width:18%;">Staff / EMP No.</th>
        <th style="width:16%;">Briefing Date</th>
        <th style="width:20%;">Understanding Check</th>
        <th style="width:21%;">Supervisor Signature</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>[ ] Confirmed [ ] Needs Refresher</td>
        <td>&nbsp;</td>
      </tr>
      <tr>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>[ ] Confirmed [ ] Needs Refresher</td>
        <td>&nbsp;</td>
      </tr>
      <tr>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>&nbsp;</td>
        <td>[ ] Confirmed [ ] Needs Refresher</td>
        <td>&nbsp;</td>
      </tr>
    </tbody>
  </table>

  <div style="margin-top:16px; font-size:10px; color:#64748b; display:flex; justify-content:space-between; border-top:1px dashed #cbd5e1; padding-top:6px;">
    <div>Hume Cement Sdn Bhd &middot; EFLOW TPM Matrix &middot; Gopeng Works, Perak, Malaysia</div>
    <div>Form Rev: 2026-Q4 &middot; Verified for Continuous Plant Operations</div>
  </div>
</div>

</body>
</html>
