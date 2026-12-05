<?php

declare(strict_types=1);

namespace TennisDraw\Bracket;

/**
 * 一个种子档位。
 *
 * rankStart/rankEnd 为种子序号（1-based，按排名），例如 3..4 是三四号种子档；
 * slots 是该档“指定区段位置集合”（0-based 槽位）。完整档的槽位数 = 种子数；
 * 最后一档若种子数不足（非 2 的幂），slots 是该档的完整候选区段集合，
 * 抽签时从中均匀选取所需数量再一一对应。
 *
 * fixed=true 表示位置由规则固定、不参与随机（1 号 -> 槽 0；2 号 -> 槽 S-1）。
 */
final class SeedTier
{
    public function __construct(
        public readonly int $id,
        public readonly int $rankStart,
        public readonly int $rankEnd,
        public readonly array $slots,
        public readonly bool $fixed = false,
    ) {
    }

    public function seedCount(): int
    {
        return $this->rankEnd - $this->rankStart + 1;
    }

    /** 档位中文名，如“1号种子（固定顶端）”“3-4号种子档”“5-8号种子档”。 */
    public function label(): string
    {
        if ($this->fixed) {
            return $this->rankStart === 1 ? '1号种子·签表顶端固定' : '2号种子·签表底端固定';
        }
        return $this->rankStart === $this->rankEnd
            ? "{$this->rankStart}号种子档"
            : "{$this->rankStart}-{$this->rankEnd}号种子档";
    }
}
