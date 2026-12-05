<?php

declare(strict_types=1);

namespace TennisDraw\Model;

use TennisDraw\DrawException;

/**
 * 抽签配置。
 *
 * @property int $drawSize 签位总数，必须是 2 的幂（8/16/32/64/128…）
 * @property int|null $seedCount 种子数；null 时按网球惯例取 min(drawSize/4, 参赛人数)
 * @property int $targetProtectionDepth 同国保护目标深度 D：要求每个深度 D 的区段
 *           （大小 2^D 个签位的子树）内同国选手至多 1 人。
 *           D=1 即保证首轮（每个 2 签位对）不同国；D=2 保证前两轮不同国；
 *           求解不可行时引擎自动按 D-1 阶梯放宽并记录。0 = 不做硬保护，只做代价优化。
 * @property string[] $roleOrder 非种子批次的抽签顺序（资格赛/幸运落败者“另抽”的批次次序）
 * @property bool $optimize 是否在随机约束抽签后做字典序同国代价的交换优化
 * @property int $optimizerPasses 交换优化最多扫描轮数
 * @property int $optimizerRestarts 随机扰动 + 下降的重启次数
 * @property int $searchNodeLimit 单批次回溯搜索节点上限（延迟护栏：有解时通常数十节点内
 *           找到；触顶视为该保护深度不可行并进入阶梯放宽，避免极端无解实例拖垮请求）
 */
final class DrawConfig
{
    public const DEFAULT_TARGET_DEPTH = 1;
    public const DEFAULT_SEARCH_NODE_LIMIT = 20_000;

    public function __construct(
        public readonly int $drawSize = 32,
        public readonly ?int $seedCount = null,
        public readonly int $targetProtectionDepth = self::DEFAULT_TARGET_DEPTH,
        public readonly array $roleOrder = [EntryRole::DIRECT, EntryRole::QUALIFIER, EntryRole::LUCKY_LOSER],
        public readonly bool $optimize = true,
        public readonly int $optimizerPasses = 24,
        public readonly int $optimizerRestarts = 6,
        public readonly int $searchNodeLimit = self::DEFAULT_SEARCH_NODE_LIMIT,
    ) {
        if ($this->drawSize < 2 || ($this->drawSize & ($this->drawSize - 1)) !== 0) {
            throw new DrawException("签位 drawSize 必须是不小于 2 的 2 的幂，收到 {$this->drawSize}", 'BAD_CONFIG');
        }
        if ($this->seedCount !== null && ($this->seedCount < 1 || $this->seedCount > $this->drawSize)) {
            throw new DrawException("种子数 seedCount 必须在 1..{$this->drawSize} 之间", 'BAD_CONFIG');
        }
        $k = (int) log($this->drawSize, 2);
        if ($this->targetProtectionDepth < 0 || $this->targetProtectionDepth > $k) {
            throw new DrawException("保护深度必须在 0..{$k} 之间", 'BAD_CONFIG');
        }
        $roles = array_map(static fn ($r) => EntryRole::normalize($r), $this->roleOrder);
        if (count($roles) !== count(array_unique($roles))) {
            throw new DrawException('roleOrder 中批次不能重复', 'BAD_CONFIG');
        }
        // 规范化为已知三种角色的一个排列（允许只抽其中若干批次？这里要求三种都在或显式子集）
        foreach ($roles as $r) {
            if (!in_array($r, EntryRole::ALL, true)) {
                throw new DrawException("未知抽签批次角色: {$r}", 'BAD_CONFIG');
            }
        }
    }

    /** 依据参赛人数推荐最小的 2 幂签位（保证轮空数 B ≤ S/2，轮空规则可表达）。 */
    public static function recommendedSize(int $playerCount): int
    {
        $size = 2;
        while ($size < $playerCount) {
            $size <<= 1;
        }
        return max(2, $size);
    }

    /** 实际种子数：显式配置优先，否则惯例 S/4（至少 1，不超过人数与签位）。 */
    public function effectiveSeedCount(int $playerCount): int
    {
        if ($this->seedCount !== null) {
            return min($this->seedCount, $playerCount);
        }
        return max(1, min(intdiv($this->drawSize, 4), $playerCount));
    }

    public function rounds(): int
    {
        return (int) log($this->drawSize, 2);
    }

    public static function fromArray(array $a): self
    {
        $roleOrder = $a['roleOrder'] ?? [EntryRole::DIRECT, EntryRole::QUALIFIER, EntryRole::LUCKY_LOSER];
        return new self(
            drawSize: (int) ($a['drawSize'] ?? 32),
            seedCount: isset($a['seedCount']) ? (int) $a['seedCount'] : null,
            targetProtectionDepth: (int) ($a['targetProtectionDepth'] ?? self::DEFAULT_TARGET_DEPTH),
            roleOrder: is_array($roleOrder) ? $roleOrder : [],
            optimize: (bool) ($a['optimize'] ?? true),
            optimizerPasses: (int) ($a['optimizerPasses'] ?? 24),
            optimizerRestarts: (int) ($a['optimizerRestarts'] ?? 6),
            searchNodeLimit: (int) ($a['searchNodeLimit'] ?? self::DEFAULT_SEARCH_NODE_LIMIT),
        );
    }

    public function toArray(): array
    {
        return [
            'drawSize' => $this->drawSize,
            'seedCount' => $this->seedCount,
            'targetProtectionDepth' => $this->targetProtectionDepth,
            'roleOrder' => array_values($this->roleOrder),
            'optimize' => $this->optimize,
            'optimizerPasses' => $this->optimizerPasses,
            'optimizerRestarts' => $this->optimizerRestarts,
            'searchNodeLimit' => $this->searchNodeLimit,
        ];
    }
}
