<?php

namespace Tests\Unit;

use App\Services\Radar;
use App\Services\Scoring;
use App\Services\TaskRules;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ScoringTest extends TestCase
{
    public function test_rating_scale(): void
    {
        $this->assertSame([0, 20, 40, 60, 80, 100], array_map(Scoring::percentage(...), [0, 1, 2, 3, 4, 5]));
        $this->assertSame('Highly Competent', Scoring::label(4));
    }

    public function test_ratings_outside_the_scale_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Scoring::percentage(6);
    }

    public function test_overall_is_total_over_maximum(): void
    {
        // the example from the specification: ten skills, 40 points out of 50
        $overall = Scoring::overall([5, 5, 4, 4, 4, 4, 4, 4, 3, 3]);
        $this->assertSame([40, 50, 80.0], [$overall->total_rating, $overall->max_possible_rating, $overall->percentage]);
    }

    public function test_a_skill_never_checked_is_not_counted_as_zero(): void
    {
        $overall = Scoring::overall([4, null, 0]);
        $this->assertSame(40.0, $overall->percentage);          // 4 of 10, not 4 of 15
        $this->assertSame([2, 1], [$overall->assessed_count, $overall->unassessed_count]);
        $this->assertFalse($overall->is_complete);
    }

    public function test_skills_the_job_does_not_ask_for_are_left_out(): void
    {
        $overall = Scoring::overall([5, 1], [true, false]);
        $this->assertSame(100.0, $overall->percentage);
        $this->assertSame(1, $overall->total_count);
    }

    public function test_nothing_rated_gives_zero_not_an_error(): void
    {
        $this->assertSame(0.0, Scoring::overall([null, null])->percentage);
        $this->assertSame(0.0, Scoring::overall([])->coverage_percentage);
    }

    public function test_gap_priorities(): void
    {
        $gap = fn (int $required, ?int $rating, string $category = 'Mechanical') => Scoring::assessGap(Scoring::score('c', 'Skill', $category, $required, $rating));

        $this->assertSame(['Achieved', 'Low'], [$gap(3, 3)->status, $gap(3, 4)->priority]);
        $this->assertSame(['Unassessed', 'Critical'], [$gap(3, null)->status, $gap(3, null)->priority]);
        $this->assertSame('Critical', $gap(5, 4)->priority);                          // job needs the top level
        $this->assertSame('Critical', $gap(3, 2, 'Safety & Compliance')->priority);   // safety skill
        $this->assertSame('High', $gap(4, 2)->priority);
        $this->assertSame('Medium', $gap(4, 3)->priority);
        $this->assertSame(40, $gap(4, 2)->gap_percentage);
        $this->assertSame(3, $gap(3, null)->shortfall);
    }

    public function test_gaps_are_listed_most_urgent_first(): void
    {
        $gaps = Scoring::analyseGaps([
            Scoring::score('ok', 'Met', 'Mechanical', 3, 3),
            Scoring::score('one', 'One short', 'Mechanical', 4, 3),
            Scoring::score('two', 'Two short', 'Mechanical', 4, 2),
            Scoring::score('new', 'Never checked', 'Mechanical', 2, null),
        ]);
        $this->assertSame(['new', 'two', 'one', 'ok'], array_map(fn ($g) => $g->competency_id, $gaps));
    }

    public function test_quarters(): void
    {
        $day = CarbonImmutable::create(2026, 12, 14);
        [$start, $end] = TaskRules::quarterBounds($day);
        $this->assertSame(['2026-10-01', '2026-12-31'], [$start->toDateString(), $end->toDateString()]);
        $this->assertSame('2026 Q4', TaskRules::cycleName($day));
        $this->assertSame('2027 Q1', TaskRules::cycleName($day, 1));
        $this->assertSame('2025 Q4', TaskRules::cycleName(CarbonImmutable::create(2026, 2, 1), -1));
        $this->assertNull(TaskRules::asDate('not a date'));
        $this->assertSame('2026-03-05', TaskRules::asDate('2026-03-05 10:00:00')->toDateString());
    }

    public function test_spider_chart_breaks_at_skills_never_checked(): void
    {
        $this->assertSame([[0, 1, 2, 3]], Radar::contiguousRuns([true, true, true, true]));
        $this->assertSame([], Radar::contiguousRuns([false, false, false]));
        $this->assertSame([[3, 4, 0]], Radar::contiguousRuns([true, false, false, true, true]));
        $this->assertSame([], Radar::contiguousRuns([true, false, true, false])); // single points make no shape

        $scores = [
            Scoring::score('a', 'Lubrication & <Greasing>', 'Mechanical', 3, 4),
            Scoring::score('b', 'Belt Tracking', 'Mechanical', 3, 2),
            Scoring::score('c', 'Lock Out Tag Out', 'Safety & Compliance', 4, null),
        ];
        $svg = Radar::svg($scores, 600, 'Ali & Co');
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('>Lubrication &amp;</text>', $svg);   // long names wrap onto two lines
        $this->assertStringContainsString('>&lt;Greasing&gt;</text>', $svg);
        $this->assertStringContainsString('1 of 3 competencies not yet assessed', $svg);
        $this->assertNotFalse(simplexml_load_string($svg));
        $this->assertStringContainsString('No competencies to plot', Radar::svg([]));
    }
}
