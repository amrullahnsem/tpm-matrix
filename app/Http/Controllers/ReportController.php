<?php

namespace App\Http\Controllers;

use App\Services\Matrix;
use App\Services\Reports;
use Illuminate\Http\Request;

/** Reports for supervisors and administrators: made when asked for, as PDF or Excel. */
class ReportController extends Controller
{
    public function index(Matrix $matrix)
    {
        return view('reports', [
            'employees' => $matrix->employees(),
            'departments' => $matrix->departments(),
            'today' => now()->toDateString(),
        ]);
    }

    public function download(Request $request, Reports $reports, string $kind)
    {
        $format = (string) $request->query('fmt', 'pdf');
        $employee = trim((string) $request->query('employee', ''));
        $department = trim((string) $request->query('department', ''));

        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 400, 'fmt must be pdf or xlsx');
        abort_unless(in_array($kind, Reports::KINDS, true), 404, "unknown report '$kind'");
        abort_if(in_array($kind, ['individual', 'progress'], true) && $employee === '', 400, 'employee is required');
        abort_if($kind === 'department' && $department === '', 400, 'department is required');

        $report = $reports->build($kind, $employee, $department);
        $file = $format === 'pdf' ? $reports->pdf($report) : $reports->xlsx($report);

        return response($file, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$report['stem'].'.'.$format.'"',
            'Content-Length' => (string) strlen($file),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
