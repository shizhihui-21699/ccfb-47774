<?php

declare(strict_types=1);

namespace TennisDraw\Bracket;

use TennisDraw\DrawException;

/**
 * 签表几何：S 个叶子签位（0-based 槽位 slot，印刷位置 = slot+1）组成的完美二叉树。
 *
 * 关键性质：
 * - 首轮对阵对：(0,1),(2,3),...，即 pairPartner(slot) = slot XOR 1；
 * - 两个签位 a,b 的选手“最早可能相遇的轮次” = (a XOR b) 的二进制位长：
 *   同首轮对 => 1；同 4 签位块但不同对 => 2；同 8 签位块 => 3（32 签时为四分之一决赛）……
 * - 深度 D 的区段（大小 2^D 的子树）编号 = slot >> D。
 */
final class BracketGeometry
{
    public readonly int $rounds;

    public function __construct(public readonly int $size)
    {
        if ($size < 2 || ($size & ($size - 1)) !== 0) {
            throw new DrawException("签位 size 必须是 2 的幂且 >=2，收到 {$size}", 'BAD_BRACKET_SIZE');
        }
        $this->rounds = $this->bitLength($size - 1); // S=32 -> 5 轮
    }

    /** 0-based 槽位 -> 签表上印刷的位置号（1-based）。 */
    public function position(int $slot): int
    {
        return $slot + 1;
    }

    /** 首轮与该槽位配对的另一个槽位。 */
    public function pairPartner(int $slot): int
    {
        return $slot ^ 1;
    }

    /** 首轮对编号（0..S/2-1）。 */
    public function pairIndex(int $slot): int
    {
        return $slot >> 1;
    }

    /**
     * 两槽位选手最早可能相遇的轮次（1 = 首轮）。
     * 同一槽位返回 0。
     */
    public function meetingRound(int $a, int $b): int
    {
        if ($a === $b) {
            return 0;
        }
        return $this->bitLength($a ^ $b);
    }

    /** 深度 $depth（1..rounds）的区段编号：同区段内的选手最早在第 depth 轮或之前相遇。 */
    public function sectionAtDepth(int $slot, int $depth): int
    {
        return $slot >> $depth;
    }

    /** 深度 $depth 的区段总数。 */
    public function sectionCountAtDepth(int $depth): int
    {
        return $this->size >> $depth;
    }

    /** 第 $h 轮（1-based）的中文名称（按常见网球签表命名）。 */
    public function roundLabel(int $h): string
    {
        $players = $this->size >> ($h - 1); // 该轮参赛人数
        $base = "第{$h}轮（{$players}强）";
        return match ($h) {
            $this->rounds => '决赛',
            $this->rounds - 1 => '半决赛',
            $this->rounds - 2 => '1/4决赛',
            $this->rounds - 3 => '1/8决赛',
            $this->rounds - 4 => '1/16决赛',
            default => $base,
        };
    }

    /** 该轮的比赛场数。 */
    public function matchesInRound(int $h): int
    {
        return $this->size >> $h;
    }

    /** @return int[] 全部槽位 0..S-1 */
    public function allSlots(): array
    {
        return range(0, $this->size - 1);
    }

    private function bitLength(int $x): int
    {
        $len = 0;
        while ($x > 0) {
            $len++;
            $x >>= 1;
        }
        return $len;
    }
}
