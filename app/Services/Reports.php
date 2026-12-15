<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The five reports, each as PDF and Excel:
 *   1. individual (with the spider chart)   2. department   3. competency gaps
 *   4. training needs                        5. progress over time
 *
 * A report is first built as plain data: a file name, a title, the parts of the PDF
 * (tables, chart, notes) and the sheets of the workbook. pdf() and xlsx() turn that into a file.
 * Nothing is written to disk: the file goes straight to the browser.
 */
class Reports
{
    public const KINDS = ['individual', 'department', 'gap', 'training', 'progress'];

    /** Width of a landscape A4 page between the margins, in mm. */
    protected const PAGE_WIDTH = 267;

    public function __construct(protected Matrix $matrix) {}

    // ------------------------------------------------------------------ formatting

    /**
     * A number with a fixed count of decimals, rounded the way the Python system prints it
     * (on the exact stored value, halves to the even digit), so both systems show the same figures.
     */
    public static function fixed(float|int $value, int $decimals = 1): string
    {
        $negative = $value < 0;
        [$whole, $fraction] = explode('.', sprintf('%.40F', abs($value)));
        $keep = substr($fraction, 0, $decimals);
        $rest = substr($fraction, $decimals);
        $half = '5'.str_repeat('0', strlen($rest) - 1);
        $digits = $whole.$keep;
        $up = strcmp($rest, $half) > 0 || ($rest === $half && ((int) substr($digits, -1)) % 2 === 1);
        if ($up) {
            $digits = (string) ((int) $digits + 1);
        }
        $digits = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
        $text = $decimals ? substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals) : $digits;

        return ($negative ? '-' : '').$text;
    }

    protected static function pct(float|int|null $value): string
    {
        return $value === null ? '-' : self::fixed($value).'%';
    }

    protected static function rating(?int $value): string
    {
        return $value === null ? 'Not assessed' : (string) $value;
    }

    /** A file name that is safe on every system. */
    protected static function fileName(string $stem): string
    {
        return preg_replace('#[\\\\/:*?"<>|\x00-\x1f]+#', '-', $stem);
    }

    protected function profileOrFail(string $employeeId): object
    {
        return $this->matrix->profile($employeeId) ?? abort(404, "Employee '$employeeId' not found");
    }

    /** One line per person and skill that needs attention, most urgent first. */
    public function trainingNeeds(?string $department = null): array
    {
        $rows = [];
        foreach ($this->matrix->employees($department ?: null) as $employee) {
            foreach ($this->matrix->profile($employee->id)->gaps as $gap) {
                if ($gap->is_actionable) {
                    $rows[] = (object) ['employee' => $employee, 'gap' => $gap];
                }
            }
        }
        usort($rows, fn ($a, $b) => [$a->gap->priority, -$a->gap->shortfall] <=> [$b->gap->priority, -$b->gap->shortfall]);

        return $rows;
    }

    // ------------------------------------------------------------------ 1. individual

    public function individual(string $employeeId): array
    {
        $profile = $this->profileOrFail($employeeId);
        $e = $profile->employee;
        $o = $profile->overall;
        $today = now()->toDateString();

        $summary = [
            ['Employee', $e->full_name],
            ['Employee No.', $e->employee_number],
            ['Position', $e->position_title],
            ['Department', $e->department],
            ['Supervisor', $e->supervisor ?: '-'],
            ['Date Joined', ($e->join_date ?: '-').' ('.($e->years_of_experience ?? '-').'y)'],
            ['Overall Competency', self::fixed($o->percentage)."%  ({$o->total_rating}/{$o->max_possible_rating})"],
            ['Assessment Coverage', "{$o->assessed_count}/{$o->total_count} assessed (".self::fixed($o->coverage_percentage).'%)'],
        ];
        $matrixHeaders = ['Competency', 'Category', 'Current', 'Required', 'Current %', 'Required %', 'Status', 'Priority', 'Shortfall'];
        $matrix = array_map(fn ($g) => [
            $g->competency_name, $g->category, self::rating($g->rating_score), self::rating($g->required_score), self::pct($g->current_percentage),
            $g->required_percentage.'%', $g->status, $g->is_actionable ? $g->priority : '-', $g->is_actionable ? (string) $g->shortfall : '0',
        ], $profile->gaps);
        $history = array_map(fn ($a) => [
            $a->assessment_date, $a->cycle_name, $a->assessor_name, "{$a->total_rating}/{$a->max_possible_rating}",
            self::fixed((float) $a->overall_percentage).'%', (string) $a->remarks,
        ], $profile->assessments);
        $training = array_map(fn ($t) => [$t->completion_date, $t->title, (string) $t->provider, $t->status, (string) $t->reassessment_cycle], $profile->training);

        return [
            'stem' => '01_individual_'.str_replace('/', '-', $e->employee_number),
            'title' => 'Individual Competency Report',
            'subtitle' => "{$e->full_name} - {$e->position_title} - generated $today",
            'parts' => [
                ['table' => [['Field', 'Value'], $summary, [45, self::PAGE_WIDTH - 45]]],
                ['heading' => 'Competency Spider Chart'],
                ['chart' => Radar::svg($profile->scores, 1000, $e->full_name)],
                ['note' => 'Solid polygon = current competency. Dashed polygon = level required for the position. A break in the solid polygon marks a competency that has not yet been assessed (not a score of zero).'],
                ['heading' => 'Competency Matrix', 'new_page' => true],
                ['table' => [$matrixHeaders, $matrix, [62, 26, 17, 17, 17, 19, 20, 19, 16]]],
                ['heading' => 'Assessment History'],
                ['table' => [['Date', 'Cycle', 'Assessor', 'Score', 'Overall', 'Remarks'], $history, [22, 42, 32, 18, 16, 87]]],
                ['heading' => 'Training History'],
                ['table' => [['Completed', 'Training', 'Provider', 'Status', 'Reassessment Cycle'], $training, [22, 62, 42, 20, 71]]],
            ],
            'sheets' => [
                'Summary' => [['Field', 'Value'], $summary],
                'Competency Matrix' => [$matrixHeaders, $matrix],
                'Assessment History' => [['Assessment Date', 'Cycle', 'Assessor', 'Score', 'Overall %', 'Remarks'], $history],
                'Training History' => [['Completion Date', 'Training', 'Provider', 'Status', 'Reassessment Cycle'], $training],
            ],
        ];
    }

    // ------------------------------------------------------------------ 2. department

    public function department(string $department): array
    {
        $employees = $this->matrix->employees($department);
        $headers = ['Employee No.', 'Name', 'Position', 'Supervisor', 'Exp.', 'Overall %', 'Assessed', 'Coverage %', 'Gaps'];
        $rows = $percentages = $ratings = $names = [];
        $achieved = $gaps = $unassessed = $critical = 0;

        foreach ($employees as $e) {
            $profile = $this->matrix->profile($e->id);
            $o = $profile->overall;
            $percentages[] = $o->percentage;
            $ownGaps = 0;
            foreach ($profile->gaps as $g) {
                $achieved += $g->status === Scoring::ACHIEVED;
                $unassessed += $g->status === Scoring::UNASSESSED;
                $ownGaps += $g->status === Scoring::GAP;
                $critical += $g->is_actionable && $g->priority === 'Critical';
            }
            $gaps += $ownGaps;
            $rows[] = [$e->employee_number, $e->full_name, $e->position_title, $e->supervisor ?: '-',
                $e->years_of_experience !== null ? $e->years_of_experience.'y' : '-',
                self::fixed($o->percentage).'%', "{$o->assessed_count}/{$o->total_count}", self::fixed($o->coverage_percentage).'%', (string) $ownGaps];
            foreach ($profile->scores as $s) {
                if ($s->required_score > 0 && $s->rating_score !== null) {
                    $ratings[$s->competency_id][] = $s->rating_score;
                    $names[$s->competency_id] = $s->competency_name;
                }
            }
        }
        usort($rows, fn ($a, $b) => (float) $b[5] <=> (float) $a[5]);

        $averages = [];
        foreach ($ratings as $id => $list) {
            $average = array_sum($list) / count($list);
            $averages[] = [$names[$id], count($list), self::fixed($average, 2), self::fixed($average * 20).'%'];
        }
        usort($averages, fn ($a, $b) => (float) $b[2] <=> (float) $a[2]);

        $count = count($percentages);
        $average = $count ? round(array_sum($percentages) / $count, 2) : 0.0;
        $lowest = $count ? min($percentages) : 0.0;
        $highest = $count ? max($percentages) : 0.0;
        $today = now()->toDateString();

        return [
            'stem' => '02_department_'.str_replace([' ', '&'], ['_', 'and'], $department),
            'title' => 'Department Competency Report',
            'subtitle' => "$department - $count employees - generated $today",
            'parts' => [
                ['table' => [['Metric', 'Value'], [
                    ['Employees', $count],
                    ['Average overall competency', self::fixed($average).'%'],
                    ['Highest / Lowest', self::fixed($highest).'% / '.self::fixed($lowest).'%'],
                    ['Competencies achieved', $achieved],
                    ['Competencies with a gap', $gaps],
                    ['Competencies not yet assessed', $unassessed],
                    ['Critical action items', $critical],
                ], [70, 80]]],
                ['heading' => 'Employees by Overall Competency'],
                ['table' => [$headers, $rows, [24, 40, 45, 38, 12, 18, 18, 20, 14]]],
                ['heading' => 'Team Average by Competency (strongest first)'],
                ['table' => [['Competency', 'Staff Assessed', 'Avg Rating', 'Avg %'], $averages, [95, 25, 25, 25]]],
            ],
            'sheets' => [
                'Summary' => [['Metric', 'Value'], [
                    ['Department', $department], ['Employees', $count], ['Average %', (float) $average], ['Minimum %', (float) $lowest],
                    ['Maximum %', (float) $highest], ['Achieved', $achieved], ['Gaps', $gaps], ['Unassessed', $unassessed], ['Critical', $critical],
                ]],
                'Employees' => [$headers, $rows],
                'Competency Averages' => [['Competency', 'Staff Assessed', 'Avg Rating', 'Avg %'], $averages],
            ],
        ];
    }

    // ------------------------------------------------------------------ 3. competency gaps

    public function gap(?string $department = null): array
    {
        $records = $this->trainingNeeds($department);
        $headers = ['Priority', 'Employee No.', 'Name', 'Position', 'Competency', 'Category', 'Req.', 'Cur.', 'Short.', 'Status'];
        $rows = array_map(fn ($r) => [
            $r->gap->priority, $r->employee->employee_number, $r->employee->full_name, $r->employee->position_title, $r->gap->competency_name,
            $r->gap->category, $r->gap->required_score, self::rating($r->gap->rating_score), $r->gap->shortfall, $r->gap->status,
        ], $records);
        $counts = array_count_values(array_map(fn ($r) => $r->gap->priority, $records));
        $today = now()->toDateString();

        return [
            'stem' => '03_competency_gap_'.($department ? str_replace(' ', '_', $department) : 'all'),
            'title' => 'Competency Gap Report',
            'subtitle' => 'Scope: '.($department ?: 'All departments').' - '.count($records)." action items - generated $today",
            'parts' => [
                ['table' => [['Priority Band', 'Count'], array_map(fn ($p) => [$p, $counts[$p] ?? 0], ['Critical', 'High', 'Medium', 'Low']), [50, 30]]],
                ['heading' => 'All Competency Gaps (most urgent first)'],
                ['table' => [$headers, $rows, [19, 22, 38, 40, 55, 26, 12, 14, 13, 20]]],
            ],
            'sheets' => ['Competency Gaps' => [$headers, $rows]],
        ];
    }

    // ------------------------------------------------------------------ 4. training needs

    /** The gap list grouped per skill: one skill needed by three people is one course, not three. */
    public function training(?string $department = null): array
    {
        $records = $this->trainingNeeds($department);
        $grouped = [];
        foreach ($records as $r) {
            $key = $r->gap->competency_name."\0".$r->gap->category;
            $grouped[$key] ??= ['name' => $r->gap->competency_name, 'category' => $r->gap->category, 'staff' => [], 'shortfall' => 0,
                'required' => 0, 'unassessed' => 0, 'priority' => $r->gap->priority];
            $grouped[$key]['staff'][$r->employee->full_name] = true;
            $grouped[$key]['shortfall'] = max($grouped[$key]['shortfall'], $r->gap->shortfall);
            $grouped[$key]['required'] = max($grouped[$key]['required'], $r->gap->required_score);
            $grouped[$key]['unassessed'] += $r->gap->status === Scoring::UNASSESSED;
        }
        $grouped = array_values($grouped);
        usort($grouped, fn ($a, $b) => [$a['priority'] !== 'Critical', -count($a['staff']), -$a['shortfall']] <=> [$b['priority'] !== 'Critical', -count($b['staff']), -$b['shortfall']]);

        $headers = ['#', 'Competency', 'Category', 'Priority', 'Staff Affected', 'Max Req.', 'Max Shortfall', 'Unassessed', 'Action'];
        $rows = [];
        foreach ($grouped as $index => $g) {
            $staff = count($g['staff']);
            $action = $g['unassessed'] === $staff ? 'Schedule assessment first' : ($g['unassessed'] ? 'Training + assess remaining' : 'Schedule training');
            $rows[] = [$index + 1, $g['name'], $g['category'], $g['priority'], $staff, $g['required'], $g['shortfall'], $g['unassessed'], $action];
        }
        $perPerson = array_map(fn ($r) => [
            $r->employee->full_name, $r->employee->employee_number, $r->employee->department, $r->employee->position_title, $r->gap->priority,
            $r->gap->competency_name, $r->gap->required_score, self::rating($r->gap->rating_score), $r->gap->shortfall, $r->gap->status,
        ], $records);
        $today = now()->toDateString();

        return [
            'stem' => '04_training_needs_'.($department ? str_replace(' ', '_', $department) : 'all'),
            'title' => 'Training Needs Report',
            'subtitle' => 'Scope: '.($department ?: 'All departments').' - '.count($grouped).' distinct training/assessment topics covering '
                .count($records)." staff-competency items - generated $today",
            'parts' => [
                ['heading' => 'Consolidated Training Plan (prioritised)'],
                ['table' => [$headers, $rows, [8, 62, 26, 19, 22, 15, 21, 20, 44]]],
                ['heading' => 'Detail by Employee'],
                ['table' => [['Employee', 'Emp. No.', 'Department', 'Position', 'Priority', 'Competency', 'Req.', 'Cur.', 'Short.', 'Status'], $perPerson, [38, 22, 30, 40, 19, 55, 12, 14, 13, 20]]],
            ],
            'sheets' => [
                'Training Plan' => [$headers, $rows],
                'By Employee' => [['Employee', 'Emp. No.', 'Department', 'Position', 'Priority', 'Competency', 'Required', 'Current', 'Shortfall', 'Status'], $perPerson],
            ],
        ];
    }

    // ------------------------------------------------------------------ 5. progress

    /** Overall score per assessment, oldest first, with the change from the one before. */
    public function progressHistory(string $employeeId): array
    {
        $detail = DB::table('assessment_scores')->groupBy('assessment_id')->selectRaw('assessment_id, COUNT(*) as n')->pluck('n', 'assessment_id');
        $history = [];
        $previous = null;
        foreach (DB::table('assessments')->where('employee_id', $employeeId)->orderBy('assessment_date')->get() as $a) {
            $percentage = (float) $a->overall_percentage;
            $history[] = (object) ['assessment' => $a, 'percentage' => $percentage, 'delta' => $previous === null ? null : round($percentage - $previous, 2),
                'has_detail' => ($detail[$a->id] ?? 0) > 0];
            $previous = $percentage;
        }

        return $history;
    }

    public function progress(string $employeeId): array
    {
        $profile = $this->profileOrFail($employeeId);
        $e = $profile->employee;
        $history = $this->progressHistory($employeeId);

        $headers = ['Date', 'Cycle', 'Assessor', 'Total', 'Max', 'Overall %', 'Change', 'Per-competency detail'];
        $rows = array_map(fn ($h) => [
            $h->assessment->assessment_date, $h->assessment->cycle_name, $h->assessment->assessor_name, (int) $h->assessment->total_rating,
            (int) $h->assessment->max_possible_rating, self::fixed($h->percentage).'%',
            $h->delta === null ? '-' : ($h->delta < 0 ? '-' : '+').self::fixed(abs($h->delta)).' pts', $h->has_detail ? 'Yes' : 'No',
        ], $history);

        $standingHeaders = ['Competency', 'Category', 'Current', 'Required', 'Current %', 'Shortfall', 'Status'];
        $standing = count($history) < 2 ? [] : array_map(fn ($s) => [
            $s->competency_name, $s->category, self::rating($s->rating_score), $s->required_score, self::pct($s->current_percentage), $s->shortfall,
            $s->rating_score === null ? Scoring::UNASSESSED : ($s->rating_score >= $s->required_score ? Scoring::ACHIEVED : Scoring::GAP),
        ], $profile->scores);

        $parts = [['heading' => 'Assessment Trend'], ['table' => [$headers, $rows, [22, 44, 32, 14, 14, 20, 20, 40]]]];
        if ($history && array_filter($history, fn ($h) => ! $h->has_detail)) {
            $parts[] = ['note' => 'Note: some assessment cycles were recorded before per-competency detail was captured, so trend movement can only be '
                .'shown at the overall-percentage level for those cycles. Re-assess to restore per-competency trending.'];
        }
        if ($standing) {
            $parts[] = ['heading' => 'Current Standing by Competency'];
            $parts[] = ['table' => [$standingHeaders, $standing, [68, 30, 20, 20, 20, 20, 28]]];
        }

        return [
            'stem' => '05_progress_'.str_replace('/', '-', $e->employee_number),
            'title' => 'Competency Progress Report',
            'subtitle' => "{$e->full_name} - {$e->position_title} - generated ".now()->toDateString(),
            'parts' => $parts,
            'sheets' => ['Progress Trend' => [$headers, $rows], 'Current Standing' => [$standingHeaders, $standing]],
        ];
    }

    // ------------------------------------------------------------------ files

    /** Build one report. $kind is one of KINDS. */
    public function build(string $kind, ?string $employee, ?string $department): array
    {
        $report = match ($kind) {
            'individual' => $this->individual((string) $employee),
            'department' => $this->department((string) $department),
            'gap' => $this->gap($department ?: null),
            'training' => $this->training($department ?: null),
            'progress' => $this->progress((string) $employee),
        };
        $report['stem'] = self::fileName($report['stem']);

        return $report;
    }

    /** The report as a PDF file (landscape A4). */
    public function pdf(array $report): string
    {
        $folder = storage_path('app/dompdf');
        if (! is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontDir($folder);
        $options->setFontCache($folder);
        $options->setTempDir($folder);
        $options->setChroot([$folder]);

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml(view('reports.pdf', ['report' => $report, 'today' => now()->toDateString()])->render(), 'UTF-8');
        $pdf->render();
        $pdf->addInfo('Title', $report['stem']);
        $pdf->addInfo('Author', 'Hume Cement Sdn Bhd (Gopeng Plant)');

        return $pdf->output();
    }

    /** The report as an Excel workbook, one sheet per table. */
    public function xlsx(array $report): string
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        foreach ($report['sheets'] as $title => [$headers, $rows]) {
            $sheet = $book->createSheet();
            $sheet->setTitle(mb_substr($title, 0, 31));
            $widths = array_map(fn ($h) => mb_strlen((string) $h), $headers);
            foreach (array_merge([$headers], $rows) as $r => $row) {
                foreach (array_values($row) as $c => $value) {
                    $value ??= '';
                    $type = is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING;
                    $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($type === DataType::TYPE_STRING ? (string) $value : $value, $type);
                    $widths[$c] = max($widths[$c] ?? 0, mb_strlen((string) $value));
                }
            }
            $last = Coordinate::stringFromColumnIndex(count($headers));
            $head = $sheet->getStyle("A1:{$last}1");
            $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E79');
            $head->getFont()->setBold(true)->setSize(11)->getColor()->setRGB('FFFFFF');
            $head->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
            foreach ($widths as $c => $longest) {
                $sheet->getColumnDimensionByColumn($c + 1)->setWidth(min(max($longest + 2, 10), 46));
            }
            $sheet->freezePane('A2');
            $sheet->setAutoFilter("A1:{$last}".(count($rows) + 1));
            $sheet->setSelectedCell('A1');
        }
        $book->setActiveSheetIndex(0);
        $book->getProperties()->setCreator('Hume Cement Sdn Bhd (Gopeng Plant)')->setTitle($report['title']);

        ob_start();
        try {
            (new Xlsx($book))->save('php://output');

            return ob_get_contents();
        } finally {
            ob_end_clean();
            $book->disconnectWorksheets();
        }
    }
}
