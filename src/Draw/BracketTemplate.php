<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Bracket geometry and the canonical tennis seed-position template.
 *
 * Positions are 1..N in leaf order of the knockout tree; the first-round
 * matches are the adjacent pairs (1,2), (3,4), ..., (N-1,N).
 *
 * Seed placement rules implemented here (the official tier structure):
 *
 *   seed 1  -> position 1            (top end of the bracket)
 *   seed 2  -> position N            (bottom end)
 *   seeds 3-4  -> the two inner slots of the two halves:
 *                 {N/2, N/2+1}                 (randomly assigned to the pair)
 *   seeds 5-8  -> one anchor per quarter:
 *                 {N/4, N/4+1, 3N/4, 3N/4+1}
 *   seeds 9-16 -> one anchor per eighth-block:
 *                 {N/8, N/8+1, 3N/8, 3N/8+1, ..., 7N/8, 7N/8+1}
 *   ... and so on, doubling the tier size each level.
 *
 * Unified formula: for a tier of size m (m = 2,4,8,...,S/2) holding seed
 * ranks m+1 .. 2m, with q = N/m, the legal slots are
 *
 *     { t*q, t*q+1 | t = 1,3,5,...,m-1 }
 *
 * The sets are disjoint across tiers and every slot is a legal draw position.
 * The random permutation *within* each tier group is the public seed draw;
 * the group geometry itself is fixed by tournament rules.
 */
final class BracketTemplate
{
    public static function isPowerOfTwo(int $n): bool
    {
        return $n >= 2 && ($n & ($n - 1)) === 0;
    }

    public static function log2(int $n): int
    {
        return (int) round(log($n, 2));
    }

    /** The other position in the same first-round match. */
    public static function partner(int $slot): int
    {
        return ($slot % 2 === 1) ? $slot + 1 : $slot - 1;
    }

    /**
     * Earliest round (1 = first round) in which players at two leaf slots can
     * meet. Equals bitLength((a-1) XOR (b-1)) = floor(log2(x)) + 1.
     */
    public static function lcaRound(int $a, int $b): int
    {
        if ($a === $b) {
            return 0;
        }
        $key = $a * 4096 + $b; // brackets are <= 1024 slots in practice
        if (isset(self::$lcaCache[$key])) {
            return self::$lcaCache[$key];
        }
        $x = ($a - 1) ^ ($b - 1);
        $round = 0;
        while ($x > 0) {
            $round++;
            $x >>= 1;
        }
        return self::$lcaCache[$key] = $round;
    }

    /** @var array<int,int> */
    private static array $lcaCache = [];

    /**
     * Legal slot set for the tier whose seeds are ranks m+1..2m.
     *
     * @return int[]
     */
    public static function tierSlots(int $n, int $m): array
    {
        if ($m < 2 || ($m & ($m - 1)) !== 0) {
            throw new DrawException("种子档大小必须是 2 的幂: {$m}");
        }
        if ($n % $m !== 0) {
            throw new DrawException("签位 {$n} 不能被档大小 {$m} 整除");
        }
        $q = intdiv($n, $m);
        $slots = [];
        for ($t = 1; $t < $m; $t += 2) {
            $slots[] = $t * $q;
            $slots[] = $t * $q + 1;
        }
        sort($slots);
        return $slots;
    }

    /**
     * Allowed positions for seed rank $rank (1-based) in an N-slot bracket.
     * @return int[]
     */
    public static function slotsForSeedRank(int $n, int $rank): array
    {
        if ($rank === 1) {
            return [1];
        }
        if ($rank === 2) {
            return [$n];
        }
        // Smallest power of two m with m >= rank - 1, i.e. the tier size.
        $m = 2;
        while ($m * 2 <= $rank - 1) {
            $m *= 2;
        }
        return self::tierSlots($n, $m);
    }

    /**
     * Full ordered seed-placement template: rank => allowed slots.
     * @return array<int, int[]>
     */
    public static function template(int $n, int $seedCount): array
    {
        $map = [];
        for ($r = 1; $r <= $seedCount; $r++) {
            $map[$r] = self::slotsForSeedRank($n, $r);
        }
        return $map;
    }

    /**
     * Pick $count slots from $slots that are spread across the bracket: the
     * sorted candidate list is split into $count contiguous segments and one
     * slot is drawn uniformly from each segment. Used for the separate
     * qualifier / lucky-loser position draws so their pools are geographically
     * distributed instead of clumped.
     *
     * @param int[] $slots sorted available positions
     * @return int[]
     */
    public static function spreadPick(array $slots, int $count, Rng $rng): array
    {
        $slots = array_values(array_unique($slots));
        sort($slots);
        $total = count($slots);
        if ($count <= 0) {
            return [];
        }
        if ($count >= $total) {
            return $slots;
        }
        $picked = [];
        $base = intdiv($total, $count);
        $remainder = $total % $count;
        $offset = 0;
        for ($i = 0; $i < $count; $i++) {
            $size = $base + ($i < $remainder ? 1 : 0);
            $segment = array_slice($slots, $offset, $size);
            $picked[] = $rng->pick($segment);
            $offset += $size;
        }
        return $picked;
    }

    /** Conventional round label for round $round (1 = first round) in an N draw. */
    public static function roundLabel(int $n, int $round): string
    {
        $players = intdiv($n, 2 ** ($round - 1)); // players still alive at round start
        return match (true) {
            $players === 2 => '决赛 Final',
            $players === 4 => '半决赛 Semifinal',
            $players === 8 => '四分之一决赛 Quarterfinal',
            default => "第{$round}轮 Round of {$players}",
        };
    }
}
