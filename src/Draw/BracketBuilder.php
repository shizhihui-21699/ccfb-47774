<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Builds the nested bracket tree / round-by-round match structure from a
 * completed slot assignment. Round 1 matches are resolved to players; later
 * rounds reference their two child match ids (winners TBD after play).
 */
final class BracketBuilder
{
    /**
     * @param array<int,string|null> $slotPlayer
     * @param array<string,Player> $byId
     * @return array<int,array{round:int,label:string,matchCount:int,matches:array}>
     */
    public static function build(int $n, array $slotPlayer, array $byId): array
    {
        $k = BracketTemplate::log2($n);
        $rounds = [];
        for ($r = 1; $r <= $k; $r++) {
            $span = 2 ** $r;
            $count = intdiv($n, $span);
            $matches = [];
            for ($m = 0; $m < $count; $m++) {
                $start = $m * $span + 1;
                $end = $start + $span - 1;
                $node = [
                    'id' => "R{$r}-M{$m}",
                    'round' => $r,
                    'index' => $m,
                    'label' => BracketTemplate::roundLabel($n, $r),
                    'slotRange' => [$start, $end],
                ];
                if ($r === 1) {
                    $sA = $start;
                    $sB = $start + 1;
                    $occA = $slotPlayer[$sA] ?? null;
                    $occB = $slotPlayer[$sB] ?? null;
                    $node['slotA'] = $sA;
                    $node['slotB'] = $sB;
                    $node['playerA'] = self::ref($occA, $byId);
                    $node['playerB'] = self::ref($occB, $byId);
                    $node['isBye'] = ($occA === SolverState::BYE || $occB === SolverState::BYE);
                    $node['byeSlot'] = $occA === SolverState::BYE ? $sA : ($occB === SolverState::BYE ? $sB : null);
                } else {
                    $prev = $rounds[$r - 2]['matches'];
                    $node['leftMatchId'] = $prev[2 * $m]['id'];
                    $node['rightMatchId'] = $prev[2 * $m + 1]['id'];
                }
                $matches[] = $node;
            }
            $rounds[] = [
                'round' => $r,
                'label' => BracketTemplate::roundLabel($n, $r),
                'matchCount' => $count,
                'matches' => $matches,
            ];
        }
        return $rounds;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function ref(?string $occ, array $byId): ?array
    {
        if ($occ === null) {
            return null;
        }
        if ($occ === SolverState::BYE) {
            return ['bye' => true, 'id' => null, 'name' => '轮空 BYE'];
        }
        $p = $byId[$occ] ?? null;
        return $p === null ? null : $p->toArray();
    }
}
