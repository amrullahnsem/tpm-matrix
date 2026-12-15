<?php

namespace Tests\Feature;

use App\Services\Access;
use App\Services\Matrix;
use App\Services\Reports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** The five reports as PDF and Excel. Today is 14 Dec 2026. */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    protected const SUPERVISOR = ['username' => 'aziz.abdullah', 'display_name' => 'Abdul Aziz Bin Abdullah', 'email' => 'aziz.abdullah@hume.net',
        'role' => 'supervisor', 'source' => 'ldap'];

    protected const TECHNICIAN = ['username' => 'ridzuan.hashim', 'display_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net',
        'role' => 'viewer', 'source' => 'ldap', 'employee_id' => 'emp-1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 09:00:00');

        DB::table('departments')->insert(['id' => 'dep-1', 'name' => 'Crusher & Quarry', 'is_active' => 1]);
        DB::table('positions')->insert(['id' => 'pos-1', 'title' => 'Technician', 'department' => 'Crusher & Quarry']);
        foreach ([['c-safe', 'Lock Out Tag Out', 'Safety & Compliance', 1, 5], ['c-lube', 'Lubrication', 'Mechanical', 2, 4],
            ['c-belt', 'Belt Tracking', 'Mechanical', 3, 3], ['c-weld', 'Welding', 'Mechanical', 4, 2]] as [$id, $name, $category, $order, $required]) {
            DB::table('competencies')->insert(['id' => $id, 'code' => strtoupper($id), 'name' => $name, 'category' => $category, 'is_active' => 1, 'sort_order' => $order]);
            DB::table('position_requirements')->insert(['position_id' => 'pos-1', 'competency_id' => $id, 'required_rating' => $required]);
        }
        $boss = 'Abdul Aziz Bin Abdullah (aziz.abdullah)';
        DB::table('employees')->insert([
            ['id' => 'emp-1', 'employee_number' => 'EMP/CRU/0001', 'full_name' => 'Mohd Ridzuan Bin Hashim', 'email' => 'ridzuan.hashim@hume.net', 'department' => 'Crusher & Quarry',
                'position_id' => 'pos-1', 'supervisor' => $boss, 'join_date' => '2021-03-15', 'years_of_experience' => 5, 'is_active' => 1],
            ['id' => 'emp-2', 'employee_number' => 'EMP/CRU/0002', 'full_name' => 'Siti Aminah', 'email' => null, 'department' => 'Crusher & Quarry',
                'position_id' => 'pos-1', 'supervisor' => $boss, 'join_date' => null, 'years_of_experience' => 2, 'is_active' => 1],
        ]);

        $matrix = app(Matrix::class);
        $matrix->recordAssessment('emp-1', 'Abdul Aziz', '2026 Q2 Periodic Review', '2026-06-20', ['c-safe' => 4, 'c-lube' => 2, 'c-belt' => 3, 'c-weld' => 2], 'First check');
        $matrix->recordAssessment('emp-1', 'Abdul Aziz', '2026 Q4 Periodic Review', '2026-12-01', ['c-safe' => 5, 'c-lube' => 2, 'c-belt' => 3, 'c-weld' => 4]);
        $matrix->recordAssessment('emp-2', 'Abdul Aziz', '2026 Q4 Periodic Review', '2026-12-02', ['c-safe' => 3, 'c-lube' => 3]);
        DB::table('training_records')->insert(['id' => 'tr-1', 'employee_id' => 'emp-1', 'title' => 'LOTO refresher', 'provider' => 'EHS', 'completion_date' => '2026-11-01',
            'status' => 'Completed', 'reassessment_cycle' => '2026 Q4 Review']);
    }

    protected function as(array $user): static
    {
        return $this->withSession([Access::SESSION_KEY => $user]);
    }

    /** Sheet name => rows of cell values, read back from a downloaded workbook. */
    protected function sheets(TestResponse $response): array
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(), 'tpm').'.xlsx';
        file_put_contents($file, $response->getContent());
        try {
            $book = IOFactory::load($file);
            $sheets = [];
            foreach ($book->getAllSheets() as $sheet) {
                $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false);
            }

            return $sheets;
        } finally {
            @unlink($file);
        }
    }

    protected function excel(string $path): array
    {
        return $this->sheets($this->as(self::SUPERVISOR)->get($path.(str_contains($path, '?') ? '&' : '?').'fmt=xlsx'));
    }

    // ---------------------------------------------------------------- page and access

    public function test_reports_page(): void
    {
        $this->as(self::SUPERVISOR)->get('/reports')->assertOk()
            ->assertSee('Reports &amp; Exports', false)->assertSee('EMP/CRU/0001 &mdash; Mohd Ridzuan Bin Hashim', false)
            ->assertSee('Crusher &amp; Quarry', false)->assertSee('5. Competency Progress Report')->assertSee('/reports/gap/download', false);
        $this->as(self::TECHNICIAN)->get('/reports')->assertForbidden();
        $this->as(self::TECHNICIAN)->get('/reports/individual/download?employee=emp-2')->assertForbidden();
    }

    public function test_requests_that_cannot_be_answered(): void
    {
        $get = fn (string $path) => $this->as(self::SUPERVISOR)->get($path);

        $get('/reports/individual/download?employee=emp-1&fmt=docx')->assertStatus(400);
        $get('/reports/individual/download')->assertStatus(400);
        $get('/reports/progress/download?fmt=xlsx')->assertStatus(400);
        $get('/reports/department/download')->assertStatus(400);
        $get('/reports/payroll/download')->assertNotFound();
        $get('/reports/individual/download?employee=nobody')->assertNotFound();
        $get('/reports/progress/download?employee=nobody&fmt=xlsx')->assertNotFound();
    }

    // ---------------------------------------------------------------- the five reports as Excel

    public function test_individual_report(): void
    {
        $response = $this->as(self::SUPERVISOR)->get('/reports/individual/download?employee=emp-1&fmt=xlsx');
        $response->assertHeader('Content-Disposition', 'attachment; filename="01_individual_EMP-CRU-0001.xlsx"');
        $sheets = $this->sheets($response);

        $this->assertSame(['Summary', 'Competency Matrix', 'Assessment History', 'Training History'], array_keys($sheets));
        $this->assertSame([
            ['Field', 'Value'], ['Employee', 'Mohd Ridzuan Bin Hashim'], ['Employee No.', 'EMP/CRU/0001'], ['Position', 'Technician'], ['Department', 'Crusher & Quarry'],
            ['Supervisor', 'Abdul Aziz Bin Abdullah (aziz.abdullah)'], ['Date Joined', '2021-03-15 (5y)'], ['Overall Competency', '70.0%  (14/20)'],
            ['Assessment Coverage', '4/4 assessed (100.0%)'],
        ], $sheets['Summary']);
        $this->assertSame([
            ['Competency', 'Category', 'Current', 'Required', 'Current %', 'Required %', 'Status', 'Priority', 'Shortfall'],
            ['Lubrication', 'Mechanical', '2', '4', '40.0%', '80%', 'Gap', 'High', '2'],
            ['Lock Out Tag Out', 'Safety & Compliance', '5', '5', '100.0%', '100%', 'Achieved', '-', '0'],
            ['Belt Tracking', 'Mechanical', '3', '3', '60.0%', '60%', 'Achieved', '-', '0'],
            ['Welding', 'Mechanical', '4', '2', '80.0%', '40%', 'Achieved', '-', '0'],
        ], $sheets['Competency Matrix']);
        $this->assertSame(['2026-12-01', '2026 Q4 Periodic Review', 'Abdul Aziz', '14/20', '70.0%', null], $sheets['Assessment History'][1]);
        $this->assertSame(['2026-06-20', '2026 Q2 Periodic Review', 'Abdul Aziz', '11/20', '55.0%', 'First check'], $sheets['Assessment History'][2]);
        $this->assertSame(['2026-11-01', 'LOTO refresher', 'EHS', 'Completed', '2026 Q4 Review'], $sheets['Training History'][1]);

        // someone with no join date
        $this->assertSame(['Date Joined', '- (2y)'], $this->excel('/reports/individual/download?employee=emp-2')['Summary'][6]);
    }

    public function test_department_report(): void
    {
        $response = $this->as(self::SUPERVISOR)->get('/reports/department/download?department='.urlencode('Crusher & Quarry').'&fmt=xlsx');
        $response->assertHeader('Content-Disposition', 'attachment; filename="02_department_Crusher_and_Quarry.xlsx"');
        $sheets = $this->sheets($response);

        // emp-1: 14/20 = 70%. emp-2: 6/10 = 60%, two of four skills checked.
        $this->assertSame([['Metric', 'Value'], ['Department', 'Crusher & Quarry'], ['Employees', 2], ['Average %', 65.0], ['Minimum %', 60.0], ['Maximum %', 70.0],
            ['Achieved', 3], ['Gaps', 3], ['Unassessed', 2], ['Critical', 3]], $sheets['Summary']);
        $this->assertSame([
            ['Employee No.', 'Name', 'Position', 'Supervisor', 'Exp.', 'Overall %', 'Assessed', 'Coverage %', 'Gaps'],
            ['EMP/CRU/0001', 'Mohd Ridzuan Bin Hashim', 'Technician', 'Abdul Aziz Bin Abdullah (aziz.abdullah)', '5y', '70.0%', '4/4', '100.0%', '1'],
            ['EMP/CRU/0002', 'Siti Aminah', 'Technician', 'Abdul Aziz Bin Abdullah (aziz.abdullah)', '2y', '60.0%', '2/4', '50.0%', '2'],
        ], $sheets['Employees']);
        $this->assertSame([
            ['Competency', 'Staff Assessed', 'Avg Rating', 'Avg %'],
            ['Lock Out Tag Out', 2, '4.00', '80.0%'], ['Welding', 1, '4.00', '80.0%'], ['Belt Tracking', 1, '3.00', '60.0%'], ['Lubrication', 2, '2.50', '50.0%'],
        ], $sheets['Competency Averages']);

        $this->assertSame([['Employee No.', 'Name', 'Position', 'Supervisor', 'Exp.', 'Overall %', 'Assessed', 'Coverage %', 'Gaps']],
            $this->excel('/reports/department/download?department=Nowhere')['Employees']);
    }

    public function test_gap_report(): void
    {
        $rows = $this->excel('/reports/gap/download')['Competency Gaps'];

        $this->assertSame(['Priority', 'Employee No.', 'Name', 'Position', 'Competency', 'Category', 'Req.', 'Cur.', 'Short.', 'Status'], $rows[0]);
        $this->assertSame([
            ['Critical', 'EMP/CRU/0002', 'Siti Aminah', 'Technician', 'Belt Tracking', 'Mechanical', 3, 'Not assessed', 3, 'Unassessed'],
            ['Critical', 'EMP/CRU/0002', 'Siti Aminah', 'Technician', 'Lock Out Tag Out', 'Safety & Compliance', 5, '3', 2, 'Gap'],
            ['Critical', 'EMP/CRU/0002', 'Siti Aminah', 'Technician', 'Welding', 'Mechanical', 2, 'Not assessed', 2, 'Unassessed'],
            ['High', 'EMP/CRU/0001', 'Mohd Ridzuan Bin Hashim', 'Technician', 'Lubrication', 'Mechanical', 4, '2', 2, 'Gap'],
            ['Medium', 'EMP/CRU/0002', 'Siti Aminah', 'Technician', 'Lubrication', 'Mechanical', 4, '3', 1, 'Gap'],
        ], array_slice($rows, 1));

        $response = $this->as(self::SUPERVISOR)->get('/reports/gap/download?department='.urlencode('Crusher & Quarry').'&fmt=xlsx');
        $response->assertHeader('Content-Disposition', 'attachment; filename="03_competency_gap_Crusher_&_Quarry.xlsx"');
        $this->assertCount(6, $this->sheets($response)['Competency Gaps']);
        $this->assertCount(1, $this->excel('/reports/gap/download?department=Nowhere')['Competency Gaps']);
    }

    public function test_training_needs_report(): void
    {
        $sheets = $this->excel('/reports/training/download');

        $this->assertSame([
            ['#', 'Competency', 'Category', 'Priority', 'Staff Affected', 'Max Req.', 'Max Shortfall', 'Unassessed', 'Action'],
            [1, 'Belt Tracking', 'Mechanical', 'Critical', 1, 3, 3, 1, 'Schedule assessment first'],
            [2, 'Lock Out Tag Out', 'Safety & Compliance', 'Critical', 1, 5, 2, 0, 'Schedule training'],
            [3, 'Welding', 'Mechanical', 'Critical', 1, 2, 2, 1, 'Schedule assessment first'],
            [4, 'Lubrication', 'Mechanical', 'High', 2, 4, 2, 0, 'Schedule training'],
        ], $sheets['Training Plan']);
        $this->assertCount(6, $sheets['By Employee']);
        $this->assertSame(['Siti Aminah', 'EMP/CRU/0002', 'Crusher & Quarry', 'Technician', 'Critical', 'Belt Tracking', 3, 'Not assessed', 3, 'Unassessed'], $sheets['By Employee'][1]);
    }

    public function test_progress_report(): void
    {
        $sheets = $this->excel('/reports/progress/download?employee=emp-1');

        $this->assertSame([
            ['Date', 'Cycle', 'Assessor', 'Total', 'Max', 'Overall %', 'Change', 'Per-competency detail'],
            ['2026-06-20', '2026 Q2 Periodic Review', 'Abdul Aziz', 11, 20, '55.0%', '-', 'Yes'],
            ['2026-12-01', '2026 Q4 Periodic Review', 'Abdul Aziz', 14, 20, '70.0%', '+15.0 pts', 'Yes'],
        ], $sheets['Progress Trend']);
        $this->assertSame(['Lock Out Tag Out', 'Safety & Compliance', '5', 5, '100.0%', 0, 'Achieved'], $sheets['Current Standing'][1]);
        $this->assertSame(['Lubrication', 'Mechanical', '2', 4, '40.0%', 2, 'Gap'], $sheets['Current Standing'][2]);

        // one assessment only: no movement to show yet
        $this->assertCount(1, $this->excel('/reports/progress/download?employee=emp-2')['Current Standing']);
    }

    // ---------------------------------------------------------------- PDF and formatting

    public function test_every_report_comes_as_a_pdf(): void
    {
        $dept = urlencode('Crusher & Quarry');
        foreach ([
            '/reports/individual/download?employee=emp-1' => '01_individual_EMP-CRU-0001.pdf',
            "/reports/department/download?department=$dept" => '02_department_Crusher_and_Quarry.pdf',
            '/reports/gap/download' => '03_competency_gap_all.pdf',
            "/reports/training/download?department=$dept" => '04_training_needs_Crusher_&_Quarry.pdf',
            '/reports/progress/download?employee=emp-1&fmt=pdf' => '05_progress_EMP-CRU-0001.pdf',
        ] as $path => $name) {
            $response = $this->as(self::SUPERVISOR)->get($path);
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename="'.$name.'"');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertGreaterThan(5000, strlen($response->getContent()));
        }
    }

    public function test_figures_are_rounded_like_the_python_system(): void
    {
        $this->assertSame(['78.0', '62.2', '62.4', '100.0', '0.0', '-1.5', '43.5', '2.67', '0.12', '4.00'], [
            Reports::fixed(78), Reports::fixed(62.25), Reports::fixed(62.35), Reports::fixed(99.95), Reports::fixed(0), Reports::fixed(-1.5),
            Reports::fixed(10 / 23 * 100), Reports::fixed(2.675, 2), Reports::fixed(0.125, 2), Reports::fixed(4, 2),
        ]);
    }

    public function test_file_names_are_safe(): void
    {
        DB::table('employees')->where('id', 'emp-2')->update(['department' => 'QUALITY ASSURANCE / CONTROL']);
        $report = app(Reports::class)->build('department', null, 'QUALITY ASSURANCE / CONTROL');
        $this->assertSame('02_department_QUALITY_ASSURANCE_-_CONTROL', $report['stem']);
    }
}
