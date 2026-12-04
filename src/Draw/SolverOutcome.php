<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/** Outcome of one bounded backtracking search. */
final class SolverOutcome
{
    /**
     * @param array<int,string|null> $assignment best complete assignment found
     * @param array<int,int> $cost
     */
    public function __construct(
        public readonly bool $complete,
        public readonly array $assignment,
        public readonly array $cost,
        public readonly int $nodes,
        public readonly int $backtracks,
        public readonly int $solutions,
        public readonly bool $budgetExceeded,
        public readonly int $hardRounds,
    ) {
    }
}
