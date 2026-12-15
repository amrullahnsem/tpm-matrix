<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\Matrix;
use App\Services\Training;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** One Point Lessons: a library everyone can read; administrators publish and retire lessons. */
class OplController extends Controller
{
    public function __construct(protected Matrix $matrix, protected Training $training) {}

    public function index(Request $request)
    {
        $dept = (string) $request->query('dept', '');
        $all = $this->training->oplLessons();

        return view('opl', [
            'allOpls' => $all,
            'opls' => array_values(array_filter($all, fn ($o) => $dept === '' || $o->department === $dept)),
            'selectedDept' => $dept,
            'departments' => $this->matrix->departments(),
            'competencies' => $this->matrix->competencies(),
            'message' => $request->query('msg'),
            'error' => $request->query('err'),
        ]);
    }

    public function show(string $lesson)
    {
        return view('opl_detail', ['opl' => $this->training->oplLesson($lesson) ?? abort(404, "One Point Lesson '$lesson' not found")]);
    }

    /** Admin only (the address starts with /admin). */
    public function save(Request $request)
    {
        $field = fn (string $name) => trim((string) $request->post($name, ''));
        $back = app(Access::class)->safeNext($field('redirect_url') ?: '/opl');
        try {
            $this->training->saveOplLesson([
                'id' => $field('id') ?: null,
                'opl_number' => $field('opl_number'),
                'title' => $field('title'),
                'opl_type' => $field('opl_type') ?: 'Basic Knowledge',
                'competency_id' => $field('competency_id') ?: null,
                'department' => $field('department') ?: 'Crusher Maintenance',
                'equipment_name' => $field('equipment_name'),
                'author_name' => $field('author_name') ?: 'EHS Lead',
                'summary_points' => $field('summary_points'),
                'safety_precautions' => $field('safety_precautions'),
                'icon' => $field('icon') ?: '📋',
            ]);
        } catch (InvalidArgumentException $problem) {
            return $this->goTo('/opl', err: $problem->getMessage());
        }
        [$path, $query] = array_pad(explode('?', $back, 2), 2, '');
        parse_str($query, $kept);

        return $this->goTo($path, 'One Point Lesson saved successfully', query: $kept);
    }

    /** Admin only. The lesson is switched off, not deleted. */
    public function delete(Request $request)
    {
        $this->training->deactivateOplLesson(trim((string) $request->post('opl_id', '')));

        return $this->goTo('/opl', 'One Point Lesson deactivated');
    }
}
