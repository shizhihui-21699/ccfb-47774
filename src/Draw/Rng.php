<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Deterministic, seedable pseudo-random generator (xorshift32).
 *
 * Every random decision in a draw attempt goes through one Rng stream that is
 * derived from the draw's master seed. Given the same seed and the same input
 * list the whole draw is reproducible, which is what makes a public draw
 * auditable and lets an official re-run / verify a result.
 */
final class Rng
{
    private int $state;

    public function __construct(?int $seed = null)
    {
        if ($seed === null) {
            $seed = random_int(1, 0x7fffffff);
        }
        // xorshift32 state must be non-zero; normalize to 32 bits.
        $this->state = ((int) $seed) & 0xffffffff;
        if ($this->state === 0) {
            $this->state = 0x9e3779b9;
        }
    }

    /** Raw 32-bit value in [0, 2^32-1]. */
    public function u32(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xffffffff;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xffffffff;
        $this->state = $x & 0xffffffff;
        return $this->state;
    }

    /** Uniform integer in [0, $maxExclusive). Rejection sampling removes modulo bias. */
    public function nextInt(int $maxExclusive): int
    {
        if ($maxExclusive <= 1) {
            return 0;
        }
        $range = 0x100000000; // 2^32
        // Largest multiple of $maxExclusive not exceeding 2^32; values below
        // $limit map to [0, max) without modulo bias.
        $limit = $range - ($range % $maxExclusive);
        while (true) {
            $v = $this->u32();
            if ($v < $limit) {
                return $v % $maxExclusive;
            }
        }
    }

    /** Fisher-Yates shuffle, returns the same array reordered. */
    public function shuffle(array $items): array
    {
        $items = array_values($items);
        $n = count($items);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = $this->nextInt($i + 1);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return $items;
    }

    /** Random element of a non-empty list. */
    public function pick(array $items): mixed
    {
        return $items[$this->nextInt(count($items))];
    }

    /** A fresh independent 32-bit seed derived from this stream. */
    public function deriveSeed(): int
    {
        return $this->u32() ^ ($this->u32() << 1) & 0xffffffff;
    }

    public function seed(): int
    {
        return $this->state;
    }
}
