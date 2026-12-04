<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Mutable search state for one solver attempt. The DFS applies/undoes
 * assignments against this object, so backtracking is literal chronological
 * rollback rather than re-running a greedy heuristic.
 */
final class SolverState
{
    public const BYE = '__BYE__';

    /** @var array<int,string|null> position(1..N) => playerId | BYE | null */
    public array $slotPlayer = [];

    /** @var array<string,int> playerId => slot */
    public array $playerSlot = [];

    /** @var array<string,int[]> country => slots of currently placed players */
    public array $countrySlots = [];

    /** @var array<int,int> round => accumulated same-country pair count */
    public array $cost = [];

    public int $nodes = 0;
    public int $backtracks = 0;
    public int $solutions = 0;

    /** @var array<int,string|null>|null best complete assignment snapshot */
    public ?array $bestAssignment = null;

    /** @var array<int,int>|null */
    public ?array $bestCost = null;

    /**
     * @param array<int,string|null> $initialSlotPlayer
     * @param array<string,Player> $playersById
     */
    public function __construct(
        public readonly int $n,
        array $initialSlotPlayer,
        array $playersById,
    ) {
        $this->cost = CostVector::zero(BracketTemplate::log2($n));
        for ($s = 1; $s <= $n; $s++) {
            $occ = $initialSlotPlayer[$s] ?? null;
            $this->slotPlayer[$s] = $occ;
            if ($occ !== null && $occ !== self::BYE && isset($playersById[$occ])) {
                $this->playerSlot[$occ] = $s;
                $country = $playersById[$occ]->country;
                $this->countrySlots[$country][] = $s;
            }
        }
    }
}
