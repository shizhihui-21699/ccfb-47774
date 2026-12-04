<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Randomised backtracking CSP solver for the open draw positions.
 *
 * Model:
 *  - variables  : still-empty bracket slots
 *  - values     : unplaced direct-entrance players
 *  - hard filter: when $hardRounds > 0, a same-country pair whose earliest
 *                 meeting round is <= $hardRounds is forbidden (policy
 *                 "strict-r1" uses 1 => no same-country first-round match)
 *  - objective  : lexicographic conflict vector (R1 count, then R2, ...)
 *
 * Search:
 *  - MRV variable selection (slot with fewest legal players; random tie-break)
 *    so dead ends are detected as early as possible
 *  - value ordering by incremental lexicographic cost, with RNG tie jitter,
 *    so different seeds explore different fair draws
 *  - chronological apply/undo backtracking
 *  - branch-and-bound against the best complete cost found
 *  - node cap + max solutions cap keep a single attempt bounded
 *
 * The solver never invents structural rules: seed slots, bye markers and the
 * separate qualifier/LL pools are already fixed in the initial state.
 */
final class BacktrackingSolver
{
    private int $rounds;

    public function __construct(
        private readonly Rng $rng,
        private readonly int $nodeCap = 12000,
        private readonly int $maxSolutions = 6,
    ) {
    }

    /**
     * @param string[] $remainingPlayerIds players that still need a slot
     * @param array<string,Player> $playersById
     */
    public function solve(
        SolverState $state,
        array $remainingPlayerIds,
        array $playersById,
        int $hardRounds,
    ): SolverOutcome {
        $this->rounds = BracketTemplate::log2($state->n);
        $status = $this->dfs($state, $remainingPlayerIds, $playersById, $hardRounds);

        $budget = $status === 'budget';
        if ($state->bestAssignment !== null) {
            return new SolverOutcome(
                complete: true,
                assignment: $state->bestAssignment,
                cost: $state->bestCost ?? $state->cost,
                nodes: $state->nodes,
                backtracks: $state->backtracks,
                solutions: $state->solutions,
                budgetExceeded: $budget,
                hardRounds: $hardRounds,
            );
        }

        // No complete solution under the hard policy (infeasible or cap hit
        // before any leaf). Return the current state so the engine can relax.
        return new SolverOutcome(
            complete: false,
            assignment: $state->slotPlayer,
            cost: $state->cost,
            nodes: $state->nodes,
            backtracks: $state->backtracks,
            solutions: $state->solutions,
            budgetExceeded: $budget,
            hardRounds: $hardRounds,
        );
    }

    /**
     * @return string 'continue' | 'stop' (enough solutions) | 'budget'
     */
    private function dfs(SolverState $st, array $pool, array $byId, int $hardRounds): string
    {
        $st->nodes++;
        if ($st->nodes > $this->nodeCap) {
            return 'budget';
        }

        // Branch-and-bound: accumulated counts only grow, so a vector that is
        // already lexicographically >= the best complete one cannot improve it.
        if ($st->bestCost !== null && CostVector::compare($st->cost, $st->bestCost) >= 0) {
            return 'continue';
        }

        // Choose the most constrained empty slot (MRV).
        $emptySlots = [];
        for ($s = 1; $s <= $st->n; $s++) {
            if ($st->slotPlayer[$s] === null) {
                $emptySlots[] = $s;
            }
        }
        if ($emptySlots === []) {
            $st->solutions++;
            if ($st->bestCost === null || CostVector::compare($st->cost, $st->bestCost) < 0) {
                $st->bestCost = $st->cost;
                $st->bestAssignment = $st->slotPlayer;
            }
            return $st->solutions >= $this->maxSolutions ? 'stop' : 'continue';
        }

        $candidatesBySlot = [];
        $minCount = PHP_INT_MAX;
        $tiedSlots = [];
        foreach ($emptySlots as $s) {
            $cands = $this->candidatesFor($st, $s, $pool, $byId, $hardRounds);
            $candidatesBySlot[$s] = $cands;
            $c = count($cands);
            if ($c < $minCount) {
                $minCount = $c;
                $tiedSlots = [$s];
            } elseif ($c === $minCount) {
                $tiedSlots[] = $s;
            }
        }

        if ($minCount === 0) {
            // Dead end: this branch cannot be completed -> backtrack.
            $st->backtracks++;
            return 'continue';
        }

        $slot = $this->rng->pick($tiedSlots);
        $candidates = $candidatesBySlot[$slot];

        // Cost-aware value ordering with random tie jitter.
        foreach ($candidates as &$cand) {
            $cand['jitter'] = $this->rng->nextInt(0x7fffffff);
        }
        unset($cand);
        usort($candidates, function (array $x, array $y): int {
            $cmp = CostVector::compare($x['delta'], $y['delta']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $x['jitter'] <=> $y['jitter'];
        });

        foreach ($candidates as $cand) {
            $pid = $cand['pid'];
            $this->apply($st, $slot, $pid, $cand['delta'], $byId);
            $status = $this->dfs($st, $pool, $byId, $hardRounds);
            $this->undo($st, $slot, $pid, $cand['delta'], $byId);
            if ($status === 'stop' || $status === 'budget') {
                return $status;
            }
        }

        return 'continue';
    }

    /**
     * Legal players for slot $s plus the incremental conflict delta each one
     * would add against already placed same-country players.
     *
     * @return array<int,array{pid:string,delta:array<int,int>}>
     */
    private function candidatesFor(
        SolverState $st,
        int $slot,
        array $pool,
        array $byId,
        int $hardRounds,
    ): array {
        $out = [];
        foreach ($pool as $pid) {
            if (isset($st->playerSlot[$pid])) {
                continue; // already placed by an earlier branch / initial phase
            }
            $player = $byId[$pid] ?? null;
            if ($player === null) {
                continue;
            }
            $delta = [];
            $illegal = false;
            foreach ($st->countrySlots[$player->country] ?? [] as $t) {
                $r = BracketTemplate::lcaRound($slot, $t);
                $delta[$r] = ($delta[$r] ?? 0) + 1;
                if ($hardRounds > 0 && $r <= $hardRounds) {
                    $illegal = true;
                    break;
                }
            }
            if ($illegal) {
                continue;
            }
            $out[] = ['pid' => $pid, 'delta' => $delta];
        }
        return $out;
    }

    /** @param array<int,int> $delta */
    private function apply(SolverState $st, int $slot, string $pid, array $delta, array $byId): void
    {
        $country = $byId[$pid]->country;
        $st->slotPlayer[$slot] = $pid;
        $st->playerSlot[$pid] = $slot;
        $st->countrySlots[$country][] = $slot;
        foreach ($delta as $r => $d) {
            $st->cost[$r] = ($st->cost[$r] ?? 0) + $d;
        }
    }

    /** @param array<int,int> $delta */
    private function undo(SolverState $st, int $slot, string $pid, array $delta, array $byId): void
    {
        $country = $byId[$pid]->country;
        $st->slotPlayer[$slot] = null;
        unset($st->playerSlot[$pid]);
        // apply() appended this slot last and descendants were already undone.
        $slots = $st->countrySlots[$country] ?? [];
        if ($slots !== []) {
            array_pop($slots);
            $st->countrySlots[$country] = $slots;
        }
        foreach ($delta as $r => $d) {
            $st->cost[$r] = max(0, ($st->cost[$r] ?? 0) - $d);
        }
    }
}
