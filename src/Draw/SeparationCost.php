<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;

/**
 * 同国分离代价模型。
 *
 * 代价是一个按轮次的计数向量 c[1..k]：c[h] = 同国选手对中“最早可能在第 h 轮相遇”
 * 的对数。目标按字典序最小化：先消灭首轮同国（c1），再压第二轮（c2）……
 * 这与“尽量在前几轮不相遇”的语义严格对应，也避免了拍权重时的量纲问题。
 */
final class SeparationCost
{
    /**
     * 计算完整分配的代价向量。
     *
     * @param array<int,string> $slotPlayer   槽位(0-based) => 选手 id（仅已占槽）
     * @param array<string,string> $countryByPlayer 选手 id => 国家代码
     * @return array<int,int> 键为轮次 1..k
     */
    public static function vector(BracketGeometry $geo, array $slotPlayer, array $countryByPlayer): array
    {
        $v = array_fill(1, $geo->rounds, 0);
        $slots = array_keys($slotPlayer);
        $n = count($slots);
        for ($i = 0; $i < $n; $i++) {
            $sa = $slots[$i];
            $pa = $slotPlayer[$sa];
            $ca = $countryByPlayer[$pa] ?? '';
            if ($ca === '') {
                continue;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $sb = $slots[$j];
                $pb = $slotPlayer[$sb];
                if ($ca === ($countryByPlayer[$pb] ?? '')) {
                    $h = $geo->meetingRound($sa, $sb);
                    if ($h >= 1) {
                        $v[$h]++;
                    }
                }
            }
        }
        return $v;
    }

    /** 字典序比较：返回 -1 表示 $a 更优，0 相同，1 表示 $b 更优。 */
    public static function compare(array $a, array $b): int
    {
        $k = max(count($a), count($b));
        for ($h = 1; $h <= $k; $h++) {
            $x = $a[$h] ?? 0;
            $y = $b[$h] ?? 0;
            if ($x !== $y) {
                return $x <=> $y;
            }
        }
        return 0;
    }

    public static function isBetter(array $candidate, array $current): bool
    {
        return self::compare($candidate, $current) < 0;
    }

    /** 仅用于展示的标量分（越早轮次权重越大，2^(k-h)）；优化决策一律用字典序向量。 */
    public static function score(array $v): int
    {
        $k = count($v) - 1;
        $score = 0;
        for ($h = 1; $h <= $k; $h++) {
            $score += ($v[$h] ?? 0) * (1 << max(0, $k - $h));
        }
        return $score;
    }

    /**
     * 交换 $sa/$sb 两槽选手后的代价增量（new - old），只扫描受影响的配对，O(P)。
     *
     * @param array<int,string> $slotPlayer
     * @param array<string,string> $countryByPlayer
     * @return array<int,int>
     */
    public static function swapDelta(BracketGeometry $geo, array $slotPlayer, array $countryByPlayer, int $sa, int $sb): array
    {
        $delta = array_fill(1, $geo->rounds, 0);
        $pa = $slotPlayer[$sa] ?? null;
        $pb = $slotPlayer[$sb] ?? null;
        if ($pa === null || $pb === null) {
            return $delta;
        }
        $ca = $countryByPlayer[$pa] ?? '';
        $cb = $countryByPlayer[$pb] ?? '';

        foreach ($slotPlayer as $s => $pid) {
            if ($s === $sa || $s === $sb) {
                continue;
            }
            $cc = $countryByPlayer[$pid] ?? '';
            if ($cc === '') {
                continue;
            }
            if ($ca !== '' && $ca === $cc) {
                // X：原在 sa，交换后到 sb
                $delta[$geo->meetingRound($sb, $s)]++;
                $delta[$geo->meetingRound($sa, $s)]--;
            }
            if ($cb !== '' && $cb === $cc) {
                // Y：原在 sb，交换后到 sa
                $delta[$geo->meetingRound($sa, $s)]++;
                $delta[$geo->meetingRound($sb, $s)]--;
            }
        }
        return $delta;
    }

    /** @param array<int,int> $delta */
    public static function applyDelta(array $v, array $delta): array
    {
        foreach ($delta as $h => $d) {
            $v[$h] = ($v[$h] ?? 0) + $d;
        }
        return $v;
    }

    /** 前 $earlyRounds 轮内的同国相遇对数（“前几轮”的直观指标）。 */
    public static function earlyCollisions(array $v, int $earlyRounds): int
    {
        $sum = 0;
        for ($h = 1; $h <= $earlyRounds; $h++) {
            $sum += $v[$h] ?? 0;
        }
        return $sum;
    }
}
