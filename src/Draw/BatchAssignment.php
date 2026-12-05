<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * 批次分配结果。
 *
 * @property array<string,int> $assignments playerId => slot（最终落位）
 * @property int $nodes 回溯搜索节点数（审计/性能观察）
 * @property list<array{playerId:string,slot:int}> $path 成功路径的分配顺序
 */
final class BatchAssignment
{
    public function __construct(
        public readonly array $assignments,
        public readonly int $nodes,
        public readonly array $path,
    ) {
    }
}
