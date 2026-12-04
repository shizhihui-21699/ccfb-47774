<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Post-search hill climbing: swap two players that occupy slots of the same
 * movable class (ordinary direct slot, qualifier pool, lucky-loser pool).
 *
 * Swapping within one class cannot break any structural rule:
 *  - seed slots are never movable (seed geometry is fixed)
 *  - bye markers and bye-anchor slots are never movable
 *  - qualifier players stay inside the qualifier pool, LL inside the LL pool
 *
 * A swap is accepted only when the lexicographic conflict vector improves, so
 * the pass can only reduce early-round same-country meetings and never create
 * a higher-priority conflict. Pair order is driven by the attempt RNG.
 */
final class SwapImprover
{
    public const CLASS_DIRECT = 'direct';
    public const CLASS_QUALIFIER = 'qualifier';
    public const CLASS_LUCKY = 'lucky_loser';

    /**
     * @param array<int,string|null> $slotPlayer
     * @param array<string,Player> $byId
     * @param array<int,string> $slotClass
     * @param array<int,int> $cost current conflict vector
     * @return array{assignment:array<int,string|null>,cost:array<int,int>,swaps:int}
     */
    public static function improve(
        array $slotPlayer,
        array $byId,
        int $n,
        array $slotClass,
        array $cost,
        Rng $rng,
        int $maxSwaps = 160,
    ): array {
        $rounds = BracketTemplate::log2($n);

        /** @var array<string,int[]> $groups class => slots */
        $groups = [
            self::CLASS_DIRECT => [],
            self::CLASS_QUALIFIER => [],
            self::CLASS_LUCKY => [],
        ];
        foreach ($slotClass as $slot => $class) {
            if (isset($groups[$class])) {
                $groups[$class][] = $slot;
            }
        }

        $swaps = 0;
        $maxPasses = 10;
        for ($pass = 0; $pass < $maxPasses && $swaps < $maxSwaps; $pass++) {
            $acceptedThisPass = false;
            foreach ($groups as $class => $slots) {
                if (count($slots) < 2) {
                    continue;
                }
                $order = $rng->shuffle($slots);
                $cnt = count($order);
                for ($i = 0; $i < $cnt && $swaps < $maxSwaps; $i++) {
                    for ($j = $i + 1; $j < $cnt && $swaps < $maxSwaps; $j++) {
                        $a = $order[$i];
                        $b = $order[$j];
                        $pa = $slotPlayer[$a] ?? null;
                        $pb = $slotPlayer[$b] ?? null;
                        if (!is_string($pa) || !is_string($pb) || $pa === SolverState::BYE || $pb === SolverState::BYE) {
                            continue;
                        }

                        // Contributions removed around the two moved players.
                        $va = self::pairsAt($pa, $a, $slotPlayer, $byId, $n, $rounds);
                        $vb = self::pairsAt($pb, $b, $slotPlayer, $byId, $n, $rounds);
                        $removed = CostVector::add($va, $vb);
                        if (isset($byId[$pa], $byId[$pb]) && $byId[$pa]->country === $byId[$pb]->country) {
                            $mutual = BracketTemplate::lcaRound($a, $b);
                            $removed[$mutual] = max(0, ($removed[$mutual] ?? 0) - 1);
                        }

                        // Perform the swap tentatively.
                        $slotPlayer[$a] = $pb;
                        $slotPlayer[$b] = $pa;

                        $wa = self::pairsAt($pa, $b, $slotPlayer, $byId, $n, $rounds);
                        $wb = self::pairsAt($pb, $a, $slotPlayer, $byId, $n, $rounds);
                        $added = CostVector::add($wa, $wb);
                        if (isset($byId[$pa], $byId[$pb]) && $byId[$pa]->country === $byId[$pb]->country) {
                            $mutual = BracketTemplate::lcaRound($a, $b);
                            $added[$mutual] = max(0, ($added[$mutual] ?? 0) - 1);
                        }

                        $delta = [];
                        foreach (array_keys($cost + $removed + $added) as $r) {
                            $delta[$r] = ($added[$r] ?? 0) - ($removed[$r] ?? 0);
                        }
                        $newCost = CostVector::add($cost, $delta);

                        if (CostVector::compare($newCost, $cost) < 0) {
                            // Accept.
                            $cost = $newCost;
                            $swaps++;
                            $acceptedThisPass = true;
                        } else {
                            // Revert.
                            $slotPlayer[$a] = $pa;
                            $slotPlayer[$b] = $pb;
                        }
                    }
                }
            }
            if (!$acceptedThisPass) {
                break;
            }
        }

        return ['assignment' => $slotPlayer, 'cost' => $cost, 'swaps' => $swaps];
    }

    /**
     * Vector of unordered same-country pairs involving player $pid when it sits
     * at slot $slot in the current assignment. Each other slot is scanned once.
     *
     * @return array<int,int>
     */
    private static function pairsAt(
        string $pid,
        int $slot,
        array $slotPlayer,
        array $byId,
        int $n,
        int $rounds,
    ): array {
        $vec = CostVector::zero($rounds);
        $player = $byId[$pid] ?? null;
        if ($player === null) {
            return $vec;
        }
        for ($t = 1; $t <= $n; $t++) {
            if ($t === $slot) {
                continue;
            }
            $occ = $slotPlayer[$t] ?? null;
            if ($occ === null || $occ === SolverState::BYE || !isset($byId[$occ])) {
                continue;
            }
            if ($byId[$occ]->country === $player->country) {
                $r = BracketTemplate::lcaRound($slot, $t);
                $vec[$r] = ($vec[$r] ?? 0) + 1;
            }
        }
        return $vec;
    }
}
