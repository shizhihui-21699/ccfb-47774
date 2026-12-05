<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * 交换优化报告（写入抽签审计记录）。
 */
final class OptimizeReport
{
    /**
     * @param array<int,int> $costBefore
     * @param array<int,int> $costAfter
     * @param list<array> $swapLog
     */
    public function __construct(
        public readonly array $costBefore,
        public readonly array $costAfter,
        public readonly int $acceptedSwaps,
        public readonly int $kicks,
        public readonly int $restarts,
        public readonly array $swapLog,
    ) {
    }

    public function toArray(): array
    {
        return [
            'enabled' => true,
            'acceptedSwaps' => $this->acceptedSwaps,
            'randomKicks' => $this->kicks,
            'restarts' => $this->restarts,
            'costBefore' => $this->costBefore,
            'costAfter' => $this->costAfter,
            'scoreBefore' => SeparationCost::score($this->costBefore),
            'scoreAfter' => SeparationCost::score($this->costAfter),
            'swapLog' => $this->swapLog,
        ];
    }
}
