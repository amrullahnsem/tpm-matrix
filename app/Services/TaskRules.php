<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * My Tasks: what is waiting for the signed-in person, most urgent first.
 *
 * Review rule: everyone is assessed once per quarter (the review cycle).
 *   due      - not yet assessed in the current quarter
 *   overdue  - the previous quarter was missed as well
 *   due soon - the quarter ends within DUE_SOON_DAYS
 */
class TaskRules
{
    public const DUE_SOON_DAYS = 31;

    protected const URGENCY_ORDER = ['overdue' => 0, 'soon' => 1, 'later' => 2, 'info' => 3];

    protected const OPEN_TRAINING = ['scheduled', 'planned', 'in progress', 'ongoing', 'booked'];

    /** First and last day of the quarter containing $day (moved by $offset quarters). */
    public static function quarterBounds(CarbonImmutable $day, int $offset = 0): array
    {
        $index = $day->year * 4 + intdiv($day->month - 1, 3) + $offset;
        $start = CarbonImmutable::create(intdiv($index, 4), ($index % 4) * 3 + 1, 1);

        return [$start, $start->addMonths(3)->subDay()];
    }

    /** e.g. "2026 Q4" */
    public static function cycleName(CarbonImmutable $day, int $offset = 0): string
    {
        [$start] = self::quarterBounds($day, $offset);

        return $start->year.' Q'.(intdiv($start->month - 1, 3) + 1);
    }

    public static function asDate(mixed $text): ?CarbonImmutable
    {
        $text = substr((string) $text, 0, 10);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $text) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Date of the person's most recent assessment, if any. */
    public static function lastAssessed(object $profile): ?CarbonImmutable
    {
        $latest = null;
        foreach ($profile->assessments as $assessment) {
            $when = self::asDate($assessment->assessment_date);
            if ($when && (! $latest || $when->gt($latest))) {
                $latest = $when;
            }
        }

        return $latest;
    }

    public static function assessedThisCycle(object $profile, CarbonImmutable $today): bool
    {
        $latest = self::lastAssessed($profile);

        return $latest !== null && $latest->gte(self::quarterBounds($today)[0]);
    }

    protected static function cycleUrgency(?CarbonImmutable $latest, CarbonImmutable $today): string
    {
        [$previousStart] = self::quarterBounds($today, -1);
        [, $cycleEnd] = self::quarterBounds($today);
        if ($latest !== null && $latest->lt($previousStart)) {
            return 'overdue';
        }

        return self::daysUntil($today, $cycleEnd) <= self::DUE_SOON_DAYS ? 'soon' : 'later';
    }

    protected static function daysUntil(CarbonImmutable $today, CarbonImmutable $day): int
    {
        return (int) round(($day->startOfDay()->getTimestamp() - $today->startOfDay()->getTimestamp()) / 86400);
    }

    protected static function plural(int $count, string $word): string
    {
        return "$count $word".($count === 1 ? '' : 's');
    }

    protected static function task(string $kind, string $title, string $detail, string $url, string $action,
        string $urgency, string $icon, ?CarbonImmutable $due = null, ?string $employeeId = null): object
    {
        return (object) [
            'kind' => $kind,          // assess | finish | training | reassess | exercise | skill | own | setup
            'title' => $title,
            'detail' => $detail,
            'url' => $url,
            'action' => $action,      // button label
            'urgency' => $urgency,    // overdue | soon | later | info
            'icon' => $icon,
            'due' => $due,
            'employee_id' => $employeeId,
            'due_label' => $urgency === 'overdue' ? 'Overdue' : ($due ? 'Due '.$due->format('d M Y') : ''),
        ];
    }

    protected static function gapsOf(object $profile): array
    {
        return array_values(array_filter($profile->gaps, fn ($g) => $g->status === Scoring::GAP));
    }

    protected static function hasOpenTraining(object $profile): bool
    {
        foreach ($profile->training as $record) {
            if (in_array(strtolower(trim((string) $record->status)), self::OPEN_TRAINING, true)) {
                return true;
            }
        }

        return false;
    }

    /** Training exercises the person still has to do themselves. */
    public static function exerciseTasks(array $assignments, CarbonImmutable $today): array
    {
        $tasks = [];
        foreach ($assignments as $a) {
            if ($a->status === 'passed') {
                continue;
            }
            $due = self::asDate($a->due_date);
            $failed = $a->status === 'failed';
            if ($due && $due->lt($today)) {
                $urgency = 'overdue';
            } elseif ($failed || ($due && self::daysUntil($today, $due) <= 7)) {
                $urgency = 'soon';
            } else {
                $urgency = 'later';
            }
            $detail = ($a->kind === 'quiz' ? 'Quiz' : 'Read and confirm')." for {$a->competency_name}.";
            if ($failed) {
                $detail .= " Last try: {$a->score}%. You need {$a->pass_mark}% to pass.";
            }
            $tasks[] = self::task('exercise', "Training: {$a->title}", $detail, "/training/{$a->id}",
                $failed ? 'Try again' : 'Start', $urgency, 'graduation', $due, $a->employee_id);
        }

        return $tasks;
    }

    /** Skills where the person finished their exercises and the supervisor should confirm the new level. */
    public static function reassessTasks(object $profile, array $assignments): array
    {
        $person = $profile->employee;
        $latest = self::lastAssessed($profile);
        $gapIds = array_map(fn ($g) => $g->competency_id, self::gapsOf($profile));
        $bySkill = [];
        foreach ($assignments as $a) {
            $bySkill[$a->competency_id][] = $a;
        }
        $tasks = [];
        foreach ($bySkill as $competencyId => $items) {
            $open = array_filter($items, fn ($a) => $a->status !== 'passed');
            if (! in_array($competencyId, $gapIds, true) || $open) {
                continue;
            }
            $finished = null;
            foreach ($items as $a) {
                $when = self::asDate($a->completed_at);
                if ($when && (! $finished || $when->gt($finished))) {
                    $finished = $when;
                }
            }
            if ($latest !== null && (! $finished || $latest->gte($finished))) {
                continue; // already re-assessed since the training
            }
            $tasks[] = self::task('reassess', "Re-assess {$person->full_name} on {$items[0]->competency_name}",
                self::plural(count($items), 'exercise').' completed. Confirm the new skill level.',
                "/assess/{$person->id}?focus=$competencyId", 'Re-assess', 'soon', 'target', null, $person->id);
        }

        return $tasks;
    }

    /**
     * Where a person stands on each skill they were told to complete.
     *
     *  passed  every exercise for the skill is passed, or the supervisor rated it at the level the job needs
     *  todo    an exercise for this skill is still open (the person's move)
     *  assess  there is no exercise for this skill; the supervisor assesses it directly
     *
     * Passing by exercise does not change the person's rating on their profile.
     */
    public static function skillProgress(array $skills, array $assignments, object $profile, CarbonImmutable $today): array
    {
        $bySkill = [];
        foreach ($assignments as $a) {
            $bySkill[$a->competency_id][] = $a;
        }
        $gaps = [];
        foreach ($profile->gaps as $g) {
            $gaps[$g->competency_id] = $g;
        }
        $items = [];
        foreach ($skills as $skill) {
            $exercises = $bySkill[$skill->competency_id] ?? [];
            $open = array_values(array_filter($exercises, fn ($a) => $a->status !== 'passed'));
            $gap = $gaps[$skill->competency_id] ?? null;
            $ratedOk = $gap && $gap->status === Scoring::ACHIEVED;
            $state = $ratedOk ? 'passed' : ($open ? 'todo' : ($exercises ? 'passed' : 'assess'));
            $due = self::asDate($skill->due_date);

            $item = clone $skill;
            $item->state = $state;
            $item->due = $due;
            $item->overdue = $due && $due->lt($today) && $state !== 'passed';
            $item->exercises = $exercises;
            $item->exercises_done = count($exercises) - count($open);
            $item->next_exercise = $open[0] ?? null;
            $item->by_exercise = $exercises && ! $open && ! $ratedOk;
            $item->rating = $gap?->rating_score;
            $item->required = $gap?->required_score;
            $items[] = $item;
        }

        return $items;
    }

    /** Assigned skills a supervisor has to assess because there is no exercise for them. */
    public static function skillTasks(object $profile, array $items, CarbonImmutable $today): array
    {
        $person = $profile->employee;
        $waiting = array_values(array_filter($items, fn ($i) => $i->state === 'assess'));
        if (! $waiting) {
            return [];
        }
        $due = null;
        foreach ($waiting as $i) {
            if ($i->due && (! $due || $i->due->lt($due))) {
                $due = $i->due;
            }
        }
        $urgency = $due && $due->lt($today) ? 'overdue' : ($due && self::daysUntil($today, $due) <= 7 ? 'soon' : 'later');
        if (count($waiting) === 1) {
            $title = "Assess {$person->full_name} on {$waiting[0]->competency_name}";
            $detail = 'You assigned this skill. Rate it to confirm the level.';
        } else {
            $title = "Assess {$person->full_name} on ".count($waiting).' assigned skills';
            $detail = "Starting with {$waiting[0]->competency_name}. Rate each one to confirm the level.";
        }

        return [self::task('skill', $title, $detail, "/assess/{$person->id}?focus={$waiting[0]->competency_id}",
            'Assess', $urgency, 'target', $due, $person->id)];
    }

    /**
     * Tasks a supervisor has for the people in their team, plus cycle progress.
     *
     * @param  callable(string): array  $getAssignments
     * @return array{0: array, 1: array{total:int, done:int}}
     */
    public static function teamTasks(iterable $profiles, CarbonImmutable $today, callable $getAssignments): array
    {
        $tasks = [];
        [, $cycleEnd] = self::quarterBounds($today);
        $total = $done = 0;
        foreach ($profiles as $profile) {
            $person = $profile->employee;
            $total++;
            $latest = self::lastAssessed($profile);
            $gaps = self::gapsOf($profile);
            $unchecked = $profile->overall->unassessed_count;

            if (! self::assessedThisCycle($profile, $today)) {
                $reason = $latest ? 'Last assessed '.$latest->format('d M Y').'.' : 'No assessment on record yet.';
                $tasks[] = self::task('assess', "Assess {$person->full_name}", "$reason {$person->position_title}.",
                    "/assess/{$person->id}", 'Assess now', self::cycleUrgency($latest, $today), 'clipboard', $cycleEnd, $person->id);

                continue;
            }

            $done++;
            if ($unchecked) {
                $tasks[] = self::task('finish', "Finish checking {$person->full_name}", self::plural($unchecked, 'skill').' not checked yet.',
                    "/assess/{$person->id}", 'Continue', self::cycleUrgency($latest, $today), 'search', $cycleEnd, $person->id);
            }
            $assignments = $getAssignments($person->id);
            $reassess = self::reassessTasks($profile, $assignments);
            array_push($tasks, ...$reassess);
            if ($gaps) {
                $openExercise = (bool) array_filter($assignments, fn ($a) => $a->status !== 'passed');
                if (! self::hasOpenTraining($profile) && ! $openExercise && ! $reassess) {
                    $critical = (bool) array_filter($gaps, fn ($g) => $g->priority === 'Critical');
                    $tasks[] = self::task('training', "Plan training for {$person->full_name}",
                        self::plural(count($gaps), 'skill gap')." and no training booked. Start with {$gaps[0]->competency_name}.",
                        "/exercises/new?employee={$person->id}&competency={$gaps[0]->competency_id}", 'Create exercise',
                        $critical ? 'soon' : 'later', 'graduation', null, $person->id);
                }
            }
        }

        return [$tasks, ['total' => $total, 'done' => $done]];
    }

    /** What a person should know about their own profile. */
    public static function ownTasks(object $profile, CarbonImmutable $today): array
    {
        $tasks = [];
        $person = $profile->employee;
        $gaps = self::gapsOf($profile);
        foreach ($profile->training as $record) {
            if (in_array(strtolower(trim((string) $record->status)), self::OPEN_TRAINING, true)) {
                $when = $record->completion_date ? " on {$record->completion_date}" : '';
                $tasks[] = self::task('own', "Training booked: {$record->title}", "{$record->status}$when.",
                    "/employee/{$person->id}", 'View', 'soon', 'graduation', null, $person->id);
            }
        }
        if ($gaps) {
            $tasks[] = self::task('own', 'You have '.self::plural(count($gaps), 'skill').' that need'.(count($gaps) === 1 ? 's' : '').' training',
                "Most important: {$gaps[0]->competency_name}. Talk to your supervisor about training.",
                "/employee/{$person->id}", 'See my profile', 'later', 'target', null, $person->id);
        }
        if (! self::assessedThisCycle($profile, $today)) {
            $tasks[] = self::task('own', 'Your assessment for this review cycle is still to come',
                'Your supervisor will rate your skills. Nothing for you to do yet.',
                "/employee/{$person->id}", 'See my profile', 'info', 'clipboard', null, $person->id);
        }

        return $tasks;
    }

    public static function sortTasks(array $tasks): array
    {
        usort($tasks, fn ($a, $b) => [self::URGENCY_ORDER[$a->urgency] ?? 9, $a->due?->format('Y-m-d') ?? '9999-12-31', $a->title]
            <=> [self::URGENCY_ORDER[$b->urgency] ?? 9, $b->due?->format('Y-m-d') ?? '9999-12-31', $b->title]);

        return $tasks;
    }

    /**
     * Everything the My Tasks page needs for one person.
     *
     * @param  callable(string): ?object  $getProfile
     * @param  callable(string): array  $getAssignments
     * @param  callable(string): array  $getSkills
     */
    public static function build(callable $getProfile, array $teamIds, ?string $ownId, array $setupWarnings,
        CarbonImmutable $today, callable $getAssignments, callable $getSkills): array
    {
        $profiles = array_filter(array_map($getProfile, $teamIds));
        [$tasks, $progress] = self::teamTasks($profiles, $today, $getAssignments);

        foreach ($teamIds as $personId) {
            $skills = $getSkills($personId);
            if (! $skills) {
                continue;
            }
            // a full assessment that is already on the list covers the assigned skills too
            if (array_filter($tasks, fn ($t) => $t->kind === 'assess' && $t->employee_id === $personId)) {
                continue;
            }
            if ($profile = $getProfile($personId)) {
                $items = self::skillProgress($skills, $getAssignments($personId), $profile, $today);
                array_push($tasks, ...self::skillTasks($profile, $items, $today));
            }
        }
        if ($ownId) {
            array_push($tasks, ...self::exerciseTasks($getAssignments($ownId), $today));
            if (! in_array($ownId, $teamIds, true) && ($own = $getProfile($ownId))) {
                array_push($tasks, ...self::ownTasks($own, $today));
            }
        }
        foreach ($setupWarnings as $warning) {
            $tasks[] = self::task('setup', 'Plant Setup needs attention', (string) $warning['text'],
                '/admin?tab='.$warning['tab'], 'Fix in Plant Setup', 'soon', 'settings');
        }
        $tasks = self::sortTasks($tasks);

        return [
            'tasks' => $tasks,
            'progress' => $progress,
            'cycle' => self::cycleName($today),
            'cycle_end' => self::quarterBounds($today)[1],
            'counts' => [
                'overdue' => count(array_filter($tasks, fn ($t) => $t->urgency === 'overdue')),
                'soon' => count(array_filter($tasks, fn ($t) => $t->urgency === 'soon')),
                'action' => count(array_filter($tasks, fn ($t) => $t->urgency !== 'info')),
            ],
        ];
    }
}
