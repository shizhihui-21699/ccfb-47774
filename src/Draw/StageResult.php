<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedTier;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\EntryRole;
use TennisDraw\Model\Player;
use TennisDraw\Random\Rng;

/**
 * 单个抽签阶段的结果（纯数据，便于会话持久化与重放）。
 *
 * @property array<string,int> $assignments playerId => slot
 * @property array<string,int> $seedRanks playerId => 种子序号
 * @property array<int,string> $byeMarkers 本阶段产生的轮空槽 => 获得者 id
 * @property array<string,mixed> $trace 审计阶段记录
 */
final class StageResult
{
    public function __construct(
        public readonly array $assignments,
        public readonly string $classId,
        public readonly string $phaseId,
        public readonly array $seedRanks = [],
        public readonly array $byeMarkers = [],
        public readonly array $trace = [],
        public readonly int $nodes = 0,
    ) {
    }

    public function toArray(): array
    {
        return [
            'assignments' => $this->assignments,
            'classId' => $this->classId,
            'phaseId' => $this->phaseId,
            'seedRanks' => $this->seedRanks,
            'byeMarkers' => $this->byeMarkers,
            'trace' => $this->trace,
            'nodes' => $this->nodes,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            assignments: $a['assignments'] ?? [],
            classId: $a['classId'] ?? '',
            phaseId: $a['phaseId'] ?? '',
            seedRanks: $a['seedRanks'] ?? [],
            byeMarkers: $a['byeMarkers'] ?? [],
            trace: $a['trace'] ?? [],
            nodes: $a['nodes'] ?? 0,
        );
    }
}
