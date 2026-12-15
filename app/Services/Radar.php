<?php

namespace App\Services;

/**
 * Spider (radar) chart as a plain SVG.
 *
 *  - one axis per skill, each 0-100% in rings of 20%
 *  - a dashed "Required" shape and an orange "Current" shape, so gaps show at a glance
 *  - a skill never checked breaks the orange shape and gets a hollow dot. It is not
 *    drawn at zero, because zero means "rated as None", which is a different statement.
 */
class Radar
{
    protected const INK = '#1b2026';

    protected const MUTED = '#6c7480';

    protected const GRID = '#dedad3';

    protected const CURRENT_FILL = 'rgba(232,89,12,0.20)';

    protected const CURRENT_STROKE = '#e8590c';

    protected const REQUIRED_FILL = 'rgba(29,36,44,0.06)';

    protected const REQUIRED_STROKE = '#2a333d';

    protected const UNASSESSED_STROKE = '#9aa5b1';

    protected const RING_LABELS = ['0', '20', '40', '60', '80', '100'];

    /** Greedy word wrap into at most two lines so many axes stay readable. */
    public static function wrapLabel(string $text, int $width = 20): array
    {
        if (mb_strlen($text) <= $width) {
            return [$text];
        }
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/', trim($text)) as $word) {
            $candidate = trim("$current $word");
            if (mb_strlen($candidate) <= $width || $current === '') {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }
        $lines[] = $current;
        if (count($lines) > 2) {
            $lines = [$lines[0], implode(' ', array_slice($lines, 1))];
        }

        return array_map(fn ($line) => mb_substr($line, 0, $width + 6), $lines);
    }

    /**
     * Runs of neighbouring axes that have a rating, going around the circle.
     * The current shape is drawn per run, so it never crosses unknown ground.
     */
    public static function contiguousRuns(array $flags): array
    {
        $n = count($flags);
        if (! in_array(true, $flags, true)) {
            return [];
        }
        if (! in_array(false, $flags, true)) {
            return [range(0, $n - 1)];
        }
        $start = 0;
        for ($i = 0; $i < $n; $i++) {
            if (! $flags[$i] && $flags[($i - 1 + $n) % $n]) {
                $start = $i;
                break;
            }
        }
        $runs = [];
        $current = [];
        for ($offset = 0; $offset < $n; $offset++) {
            $i = ($start + $offset) % $n;
            if ($flags[$i]) {
                $current[] = $i;
            } else {
                if (count($current) >= 2) {
                    $runs[] = $current;
                }
                $current = [];
            }
        }
        if (count($current) >= 2) {
            $runs[] = $current;
        }

        return $runs;
    }

    protected static function f(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    protected static function polygon(array $points): string
    {
        return implode(' ', array_map(fn ($p) => self::f($p[0]).','.self::f($p[1]), $points));
    }

    /** @param  array<object>  $scores  lines from Scoring::score() */
    public static function svg(array $scores, int $size = 1000, string $employeeName = '', bool $showLegend = true): string
    {
        $scores = array_values($scores);
        $count = count($scores);
        if ($count < 3) {
            $message = $count ? 'At least 3 skills are needed to draw the chart' : 'No competencies to plot';

            return '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="120" viewBox="0 0 400 120">'
                .'<text x="200" y="60" text-anchor="middle" fill="'.self::MUTED.'" font-family="Segoe UI,Arial,sans-serif" font-size="14">'
                .$message.'</text></svg>';
        }

        $cx = $cy = $size / 2;
        $radius = $size * 0.36;
        $angles = [];
        for ($i = 0; $i < $count; $i++) {
            $angles[] = deg2rad(-90 + $i * 360 / $count); // start at 12 o'clock
        }
        $point = fn (int $i, float $fraction) => [$cx + $radius * $fraction * cos($angles[$i]), $cy + $radius * $fraction * sin($angles[$i])];
        $e = fn (string $text) => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $all = range(0, $count - 1);

        $assessed = array_map(fn ($s) => $s->rating_score !== null, $scores);
        $unassessed = count(array_filter($assessed, fn ($flag) => ! $flag));

        $parts = [
            '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$size.' '.$size.'" role="img" '
                .'aria-label="Competency spider chart for '.$e($employeeName ?: 'employee').'">',
            '<defs><style>'
                .'.lbl { font-family:Segoe UI,Arial,sans-serif; font-size:11px; fill:'.self::INK.'; }'
                .'.tick { font-family:Segoe UI,Arial,sans-serif; font-size:9px; fill:'.self::MUTED.'; }'
                .'</style></defs>',
            '<rect width="'.$size.'" height="'.$size.'" fill="#ffffff"/>',
        ];

        // rings every 20%
        for ($step = 1; $step <= 5; $step++) {
            $ring = array_map(fn ($i) => $point($i, $step / 5), $all);
            $parts[] = '<polygon points="'.self::polygon($ring).'" fill="none" stroke="'.self::GRID.'" stroke-width="1"/>';
        }
        $parts[] = '<circle cx="'.self::f($cx).'" cy="'.self::f($cy).'" r="2" fill="'.self::MUTED.'"/>';

        // spokes
        foreach ($all as $i) {
            [$x, $y] = $point($i, 1.0);
            $parts[] = '<line x1="'.self::f($cx).'" y1="'.self::f($cy).'" x2="'.self::f($x).'" y2="'.self::f($y).'" stroke="'.self::GRID.'" stroke-width="1"/>';
        }

        // required shape
        $required = array_map(fn ($i) => $point($i, $scores[$i]->required_percentage / 100), $all);
        $parts[] = '<polygon points="'.self::polygon($required).'" fill="'.self::REQUIRED_FILL.'" stroke="'.self::REQUIRED_STROKE
            .'" stroke-width="2" stroke-dasharray="7 4" stroke-linejoin="round"/>';

        // current shape, broken where a skill was never checked
        foreach (self::contiguousRuns($assessed) as $run) {
            $points = array_map(fn ($i) => $point($i, $scores[$i]->current_percentage / 100), $run);
            $parts[] = '<polygon points="'.self::polygon($points).'" fill="'.self::CURRENT_FILL.'" stroke="'.self::CURRENT_STROKE
                .'" stroke-width="2.5" stroke-linejoin="round"/>';
        }

        // dots
        foreach ($all as $i) {
            $score = $scores[$i];
            if ($score->rating_score === null) {
                [$x, $y] = $point($i, 1.0);
                $parts[] = '<circle cx="'.self::f($x).'" cy="'.self::f($y).'" r="5" fill="#ffffff" stroke="'.self::UNASSESSED_STROKE
                    .'" stroke-width="2" stroke-dasharray="2 2"/>';

                continue;
            }
            [$x, $y] = $point($i, $score->current_percentage / 100);
            $colour = $score->rating_score < $score->required_score ? '#c0392b' : '#1e7e34';
            $parts[] = '<circle cx="'.self::f($x).'" cy="'.self::f($y).'" r="3.5" fill="'.$colour.'"/>';
        }

        // skill names
        $labelRadius = $radius + 26;
        foreach ($all as $i) {
            $cos = cos($angles[$i]);
            $sin = sin($angles[$i]);
            $x = $cx + $labelRadius * $cos;
            $y = $cy + $labelRadius * $sin;
            $anchor = $cos > 0.12 ? 'start' : ($cos < -0.12 ? 'end' : 'middle');
            [$dy, $valign] = $sin > 0.25 ? [3.0, 'hanging'] : ($sin < -0.25 ? [3.0, 'auto'] : [0.0, 'middle']);
            foreach (self::wrapLabel($scores[$i]->competency_name) as $line => $text) {
                $parts[] = '<text x="'.self::f($x).'" y="'.self::f($y + $dy + $line * 12).'" text-anchor="'.$anchor
                    .'" dominant-baseline="'.$valign.'" class="lbl">'.$e($text).'</text>';
            }
        }

        // ring numbers
        foreach (self::RING_LABELS as $index => $label) {
            $step = $index + 1;
            $parts[] = '<text x="'.self::f($cx + 6).'" y="'.self::f($cy - $radius * ($step / 5) + 3).'" class="tick">'.$label.'</text>';
        }

        // title and legend
        $parts[] = '<text x="'.self::f($size / 2).'" y="28" text-anchor="middle" class="lbl" style="font-size:15px;font-weight:600">'
            .'Crusher TPM Competency Matrix'.($employeeName !== '' ? ' - '.$e($employeeName) : '').'</text>';

        if ($unassessed) {
            $parts[] = '<text x="'.self::f($size / 2).'" y="'.($size - 14).'" text-anchor="middle" class="tick" fill="#c0392b">'
                ."$unassessed of $count competencies not yet assessed (current polygon is incomplete)</text>";
        }

        if ($showLegend) {
            $entries = [
                [self::CURRENT_STROKE, 'Current competency', false],
                [self::REQUIRED_STROKE, 'Required for position', true],
                [self::UNASSESSED_STROKE, 'Not yet assessed', false],
            ];
            $legendY = $size - ($unassessed ? 44 : 26);
            foreach ($entries as $index => [$colour, $label, $dashed]) {
                $x = $size / 2 - 230 + $index * 155;
                $parts[] = '<rect x="'.self::f($x).'" y="'.($legendY - 8).'" width="16" height="9" fill="none" stroke="'.$colour
                    .'" stroke-width="2"'.($dashed ? ' stroke-dasharray="5 3"' : '').' rx="2"/>';
                $parts[] = '<text x="'.self::f($x + 22).'" y="'.$legendY.'" class="tick">'.$e($label).'</text>';
            }
        }

        $parts[] = '</svg>';

        return implode("\n", $parts);
    }
}
