<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/** The signed-in person's task list. Built once per request, as the menu badge needs it on every page. */
class TaskBoard
{
    protected ?array $built = null;

    public function __construct(protected Access $access, protected Matrix $matrix) {}

    public function forUser(?array $user): array
    {
        $today = CarbonImmutable::today();
        if (! $user) {
            return ['tasks' => [], 'progress' => ['total' => 0, 'done' => 0], 'counts' => ['overdue' => 0, 'soon' => 0, 'action' => 0],
                'cycle' => TaskRules::cycleName($today), 'cycle_end' => TaskRules::quarterBounds($today)[1]];
        }
        if ($this->built !== null) {
            return $this->built;
        }

        $role = $this->access->roleOf($user);
        $teamIds = $role === 'viewer' ? [] : $this->matrix->employees()
            ->filter(fn ($e) => $this->access->supervises($user, $e))->pluck('id')->all();

        return $this->built = TaskRules::build(
            fn (string $id) => $this->matrix->profile($id),
            $teamIds,
            ($user['employee_id'] ?? null) ?: null,
            $role === 'admin' ? $this->matrix->setupWarnings() : [],
            $today,
            fn (string $id) => $this->matrix->assignments($id),
            fn (string $id) => $this->matrix->skillAssignments($id),
        );
    }

    /** Number for the menu badge. It must never break a page. */
    public function count(?array $user): int
    {
        try {
            return (int) $this->forUser($user)['counts']['action'];
        } catch (\Throwable) {
            return 0;
        }
    }

    public function forget(): void
    {
        $this->built = null;
        $this->matrix->forget();
    }
}
