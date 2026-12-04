<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * The complete, auditable draw result. Everything needed to render the bracket,
 * serve JSON, and reproduce / verify the draw is here.
 */
final class DrawResult
{
    /**
     * @param Player[] $players
     * @param array<string,Player> $playersById
     * @param array<int,string|null> $slotPlayer position => playerId | '__BYE__' | null
     * @param array<int,array{rank:int,playerId:string,slot:int,group:string}> $seedPlacements
     * @param array{count:int,recipientIds:string[],markers:array<int,int>,anchors:array<int,array{playerId:string,slot:int,byeSlot:int}>} $byePlan
     * @param array{poolSlots:int[],assignments:array<int,string>} $qualifierDraw
     * @param array{poolSlots:int[],assignments:array<int,string>} $luckyLoserDraw
     * @param array<int,array> $rounds
     * @param array<int,int> $cost
     * @param array<int,array> $conflicts
     * @param array<int,array> $audit
     * @param string[] $warnings
     * @param array<int,array> $templateGroups
     * @param array<int,string> $slotClass
     */
    public function __construct(
        public readonly string $drawId,
        public readonly int $masterSeed,
        public readonly string $tournamentName,
        public readonly string $generatedAt,
        public readonly DrawConfig $config,
        public readonly int $bracketSize,
        public readonly array $players,
        public readonly array $playersById,
        public readonly array $slotPlayer,
        public readonly array $seedPlacements,
        public readonly array $byePlan,
        public readonly array $qualifierDraw,
        public readonly array $luckyLoserDraw,
        public readonly array $rounds,
        public readonly array $cost,
        public readonly array $conflicts,
        public readonly array $audit,
        public readonly array $warnings = [],
        public readonly array $templateGroups = [],
        public readonly array $slotClass = [],
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'drawId' => $this->drawId,
            'masterSeed' => $this->masterSeed,
            'tournamentName' => $this->tournamentName,
            'generatedAt' => $this->generatedAt,
            'bracketSize' => $this->bracketSize,
            'seedCount' => $this->config->resolvedSeedCount(),
            'policy' => $this->config->policy,
            'config' => [
                'maxAttempts' => $this->config->maxAttempts,
                'nodeBudget' => $this->config->nodeBudget,
                'targetEarlyRounds' => $this->config->targetEarlyRounds,
                'seedPlayerIds' => $this->config->seedPlayerIds,
            ],
            'players' => array_map(static fn (Player $p): array => $p->toArray(), $this->players),
            'slots' => array_map(
                fn (int $s): array => [
                    'position' => $s,
                    'occupant' => $this->slotPlayer[$s] ?? null,
                    'bye' => ($this->slotPlayer[$s] ?? null) === SolverState::BYE,
                    'player' => isset($this->playersById[$this->slotPlayer[$s] ?? ''])
                        ? $this->playersById[$this->slotPlayer[$s]]->toArray()
                        : (($this->slotPlayer[$s] ?? null) === SolverState::BYE ? ['bye' => true] : null),
                    'class' => $this->slotClass[$s] ?? null,
                ],
                range(1, $this->bracketSize),
            ),
            'seedPlacements' => $this->seedPlacements,
            'byePlan' => $this->byePlan,
            'qualifierDraw' => $this->qualifierDraw,
            'luckyLoserDraw' => $this->luckyLoserDraw,
            'rounds' => $this->rounds,
            'countryConflictCost' => $this->cost,
            'countryConflicts' => $this->conflicts,
            'audit' => $this->audit,
            'warnings' => $this->warnings,
            'templateGroups' => $this->templateGroups,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode(
            $this->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );
    }
}
