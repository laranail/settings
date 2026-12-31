<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Services\Access;

use Closure;
use Simtabi\Laranail\Settings\Data\Subject;
use Simtabi\Laranail\Settings\Enums\Ability;

/**
 * Collects what the {@see AccessGuard} did not deny while a callback runs, so that a stored answer
 * can be checked again before it is given a second time.
 */
final class DecisionLog
{
    /** @var array<string, array{Ability, Subject}>|null null while nothing is recording */
    private ?array $entries = null;

    public function add(Ability $ability, Subject $subject): void
    {
        if ($this->entries !== null) {
            $this->entries[$ability->value . '|' . serialize($subject)] = [$ability, $subject];
        }
    }

    /**
     * Run the callback and return its result with the decisions made while it ran.
     *
     * @template T
     *
     * @param Closure(): T $callback
     *
     * @return array{T, list<array{Ability, Subject}>}
     */
    public function record(Closure $callback): array
    {
        $outer = $this->entries;
        $this->entries = [];

        try {
            $result = $callback();

            return [$result, $this->collected()];
        } finally {
            $this->entries = $outer;
        }
    }

    /** @return list<array{Ability, Subject}> */
    private function collected(): array
    {
        return array_values($this->entries ?? []);
    }
}
