<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Lexicographic same-country conflict cost.
 *
 * cost[r] = number of same-country player pairs whose earliest possible meeting
 * round is r (1 = first round). Minimising the vector lexicographically is
 * exactly the policy "keep same-country players apart in the earliest rounds
 * first", without fragile numeric weights.
 */
final class CostVector
{
    /** @return array<int,int> round => 0 */
    public static function zero(int $rounds): array
    {
        $v = [];
        for ($r = 1; $r <= $rounds; $r++) {
            $v[$r] = 0;
        }
        return $v;
    }

    /** Lexicographic compare: -1 if $a < $b (better), 0 equal, 1 if $a > $b. */
    public static function compare(array $a, array $b): int
    {
        $max = max(array_keys($a) + array_keys($b) + [1]);
        for ($r = 1; $r <= $max; $r++) {
            $va = $a[$r] ?? 0;
            $vb = $b[$r] ?? 0;
            if ($va !== $vb) {
                return $va < $vb ? -1 : 1;
            }
        }
        return 0;
    }

    /** @return array<int,int> */
    public static function add(array $cost, array $delta): array
    {
        foreach ($delta as $r => $d) {
            $cost[$r] = ($cost[$r] ?? 0) + $d;
        }
        return $cost;
    }

    public static function meetsEarlyTarget(array $cost, int $rounds): bool
    {
        for ($r = 1; $r <= $rounds; $r++) {
            if (($cost[$r] ?? 0) !== 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * Full recomputation of the conflict vector for a completed slot assignment.
     *
     * @param array<int,string|null> $slotPlayer position => player id | '__BYE__' | null
     * @param array<string,Player> $byId
     * @return array<int,int>
     */
    public static function bucketsForAssignment(array $slotPlayer, array $byId, int $n): array
    {
        $rounds = BracketTemplate::log2($n);
        $cost = self::zero($rounds);
        for ($a = 1; $a <= $n; $a++) {
            $pa = $slotPlayer[$a] ?? null;
            if ($pa === null || $pa === SolverState::BYE || !isset($byId[$pa])) {
                continue;
            }
            for ($b = $a + 1; $b <= $n; $b++) {
                $pb = $slotPlayer[$b] ?? null;
                if ($pb === null || $pb === SolverState::BYE || !isset($byId[$pb])) {
                    continue;
                }
                if ($byId[$pa]->country === $byId[$pb]->country) {
                    $r = BracketTemplate::lcaRound($a, $b);
                    $cost[$r] = ($cost[$r] ?? 0) + 1;
                }
            }
        }
        return $cost;
    }
}
