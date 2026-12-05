<?php

declare(strict_types=1);

namespace TennisDraw\Bracket;

/**
 * 标准网球种子位置表（ITF/ATP 签表惯例的递归构造）。
 *
 * 以 S=32 为例（0-based 槽位）：
 *   1 号种子 -> {0}        （印刷位置 1，签表最顶端，固定）
 *   2 号种子 -> {31}       （印刷位置 32，签表最底端，固定）
 *   3-4 号档 -> {15,16}    （两个半区中央的一对边界：印刷 16 / 17，随机落位）
 *   5-8 号档 -> {7,8,23,24}（每个 8 签位四分之一区的内侧边界）
 *   9-16 档  -> {3,4,11,12,19,20,27,28}（每个 4 签位小区的外侧边界）
 *
 * 构造方法：第 d 档（d>=2，覆盖排名 2^(d-1)+1 .. 2^d）对应大小 L=S/2^(d-1) 的
 * 块，取每块的两个边界签位，再减去更高档已占用的边界——剩下的恰好是本档区段集合。
 * 该构造保证：同档种子分散在不同深层区段，种子之间最早相遇轮次符合签表递进规则
 * （1/2 决赛才相遇；1/2 与 3/4 半决赛相遇；前四与 5-8 四分之一决赛相遇……）。
 */
final class SeedPlacement
{
    /**
     * 生成前 $seedCount 个种子的档位计划（按抽签先后顺序）。
     *
     * @return SeedTier[]
     */
    public static function tiers(BracketGeometry $geo, int $seedCount): array
    {
        $s = $geo->size;
        $seedCount = max(0, min($seedCount, $s));
        $tiers = [];
        $used = [];

        if ($seedCount >= 1) {
            $tiers[] = new SeedTier(id: 0, rankStart: 1, rankEnd: 1, slots: [0], fixed: true);
            $used[0] = true;
        }
        if ($seedCount >= 2) {
            $bottom = $s - 1;
            $tiers[] = new SeedTier(id: 1, rankStart: 2, rankEnd: 2, slots: [$bottom], fixed: true);
            $used[$bottom] = true;
        }

        $d = 2;
        while (true) {
            $rankStart = (1 << ($d - 1)) + 1; // d=2 -> 3
            if ($rankStart > $seedCount) {
                break;
            }
            $fullEnd = 1 << $d;               // d=2 -> 4
            $rankEnd = min($fullEnd, $seedCount);

            $blockSize = $s >> ($d - 1);     // 本层块大小 L
            $blockCount = 1 << ($d - 1);     // 块数 = 本档种子满额数
            $boundaries = [];
            for ($b = 0; $b < $blockCount; $b++) {
                $base = $b * $blockSize;
                $boundaries[] = $base;
                $boundaries[] = $base + $blockSize - 1;
            }

            $slots = [];
            foreach ($boundaries as $slot) {
                if (!isset($used[$slot])) {
                    $slots[] = $slot;
                    $used[$slot] = true;
                }
            }
            sort($slots);

            $tiers[] = new SeedTier(
                id: $d,
                rankStart: $rankStart,
                rankEnd: $rankEnd,
                slots: $slots,
                fixed: false,
            );

            if ($seedCount <= $fullEnd) {
                break; // 最后一档（可能不满员）
            }
            $d++;
        }

        return $tiers;
    }

    /**
     * 给定种子序号（1-based），返回它在“规范（非随机）位置表”中的槽位。
     * 主要用于文档/测试；实际抽签在档内均匀随机。
     */
    public static function canonicalSlot(BracketGeometry $geo, int $seedRank): int
    {
        foreach (self::tiers($geo, max($seedRank, 2)) as $tier) {
            if ($seedRank >= $tier->rankStart && $seedRank <= $tier->rankEnd) {
                $offset = $seedRank - $tier->rankStart;
                // 固定档只有一个槽；随机档按排序后的槽位取（仅作确定性参照）
                return $tier->slots[min($offset, count($tier->slots) - 1)];
            }
        }
        throw new \TennisDraw\DrawException("种子序号 {$seedRank} 超出位置表范围", 'BAD_SEED_RANK');
    }
}
