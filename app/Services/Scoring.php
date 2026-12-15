<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * The three scoring rules of the TPM Competency Matrix. No database here.
 *
 *  1. Rating scale: 0-5 becomes 0-100%.
 *  2. Overall score = total rating / maximum possible rating * 100.
 *  3. Gap check: compare the required level with the rated level.
 *
 * A skill that was never rated is null ("Unassessed"), not zero. Zero is a
 * supervisor's judgement; "never checked" is a different thing and must not
 * pull the overall score down or create false training needs.
 */
class Scoring
{
    public const MIN_RATING = 0;

    public const MAX_RATING = 5;

    /** rating => [percentage, label] */
    public const RATING_SCALE = [
        5 => [100, 'Expert'],
        4 => [80, 'Highly Competent'],
        3 => [60, 'Reasonably Competent'],
        2 => [40, 'Under Training / Needs Refresher'],
        1 => [20, 'Low or Very Basic'],
        0 => [0, 'None'],
    ];

    public const ACHIEVED = 'Achieved';

    public const GAP = 'Gap';

    public const UNASSESSED = 'Unassessed';

    /** Shortfalls in these categories are always Critical. */
    public const SAFETY_CATEGORIES = ['Safety & Compliance'];

    protected const PRIORITY_ORDER = ['Critical' => 0, 'High' => 1, 'Medium' => 2, 'Low' => 3];

    public static function validate(mixed $rating): int
    {
        if (! is_int($rating)) {
            throw new InvalidArgumentException('rating must be a whole number, got '.var_export($rating, true));
        }
        if ($rating < self::MIN_RATING || $rating > self::MAX_RATING) {
            throw new InvalidArgumentException('rating must be between '.self::MIN_RATING.' and '.self::MAX_RATING.", got $rating");
        }

        return $rating;
    }

    public static function percentage(int $rating): int
    {
        return self::RATING_SCALE[self::validate($rating)][0];
    }

    public static function label(int $rating): string
    {
        return self::RATING_SCALE[self::validate($rating)][1];
    }

    /** The scale lowest first, for forms: [{value, label, percentage}]. */
    public static function scale(): array
    {
        $rows = [];
        for ($rating = self::MIN_RATING; $rating <= self::MAX_RATING; $rating++) {
            $rows[] = (object) ['value' => $rating, 'label' => self::label($rating), 'percentage' => self::percentage($rating)];
        }

        return $rows;
    }

    /**
     * Overall score for a list of ratings (int, or null where never rated).
     * $requiredOnly marks which entries the job actually asks for; the others are left out.
     */
    public static function overall(array $ratings, ?array $requiredOnly = null): object
    {
        $ratings = array_values($ratings);
        if ($requiredOnly !== null) {
            $requiredOnly = array_values($requiredOnly);
            if (count($requiredOnly) !== count($ratings)) {
                throw new InvalidArgumentException('requiredOnly must be the same length as ratings');
            }
        }

        $total = $assessed = $unassessed = $maximum = 0;
        foreach ($ratings as $index => $rating) {
            if ($requiredOnly !== null && ! $requiredOnly[$index]) {
                continue;
            }
            if ($rating === null) {
                $unassessed++;

                continue;
            }
            $total += self::validate($rating);
            $assessed++;
            $maximum += self::MAX_RATING;
        }
        $count = $assessed + $unassessed;

        return (object) [
            'total_rating' => $total,
            'max_possible_rating' => $maximum,
            'percentage' => $maximum ? round($total / $maximum * 100, 2) : 0.0,
            'assessed_count' => $assessed,
            'unassessed_count' => $unassessed,
            'total_count' => $count,
            'coverage_percentage' => $count ? $assessed / $count * 100 : 0.0,
            'is_complete' => $unassessed === 0,
        ];
    }

    /** One line of the matrix: what the job needs and what the person was rated. */
    public static function score(string $id, string $name, string $category, int $required, ?int $rating): object
    {
        self::validate($required);
        if ($rating !== null) {
            self::validate($rating);
        }

        return (object) [
            'competency_id' => $id,
            'competency_name' => $name,
            'category' => $category,
            'required_score' => $required,
            'rating_score' => $rating,
            'current_percentage' => $rating === null ? null : self::percentage($rating),
            'required_percentage' => self::percentage($required),
            'shortfall' => $rating === null ? $required : max(0, $required - $rating),
        ];
    }

    /**
     * Gap verdict and training priority for one skill.
     *
     *  Unassessed                              -> Critical (check it first)
     *  Gap, job needs level 5 or safety skill  -> Critical
     *  Gap of 2 levels or more                 -> High
     *  Gap of 1 level                          -> Medium
     *  Achieved                                -> Low
     */
    public static function assessGap(object $score): object
    {
        if ($score->rating_score === null) {
            $status = self::UNASSESSED;
        } elseif ($score->rating_score < $score->required_score) {
            $status = self::GAP;
        } else {
            $status = self::ACHIEVED;
        }

        if ($status === self::ACHIEVED) {
            $priority = 'Low';
        } elseif ($status === self::UNASSESSED) {
            $priority = 'Critical';
        } elseif ($score->required_score === self::MAX_RATING || in_array($score->category, self::SAFETY_CATEGORIES, true)) {
            $priority = 'Critical';
        } elseif ($score->shortfall >= 2) {
            $priority = 'High';
        } else {
            $priority = 'Medium';
        }

        $gap = clone $score;
        $gap->status = $status;
        $gap->priority = $priority;
        $gap->gap_percentage = $score->current_percentage === null ? 0 : max(0, $score->required_percentage - $score->current_percentage);
        $gap->is_actionable = $status !== self::ACHIEVED;
        $gap->sort_key = [self::PRIORITY_ORDER[$priority], -$score->shortfall, -$score->required_score];

        return $gap;
    }

    /** Every skill assessed, most urgent first. */
    public static function analyseGaps(iterable $scores): array
    {
        $results = [];
        foreach ($scores as $score) {
            $results[] = self::assessGap($score);
        }
        usort($results, fn ($a, $b) => $a->sort_key <=> $b->sort_key);

        return $results;
    }
}
