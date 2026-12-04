<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Draw configuration supplied by the tournament service / referee console.
 *
 * policy:
 *  - optimize  : lexicographically minimise same-country pairs by earliest round
 *  - strict-r1 : first try to forbid same-country first-round matches (hard),
 *                and if the instance is infeasible / search budget runs out,
 *                relax to plain optimisation and record the relaxation in audit
 */
final class DrawConfig
{
    public const POLICY_OPTIMIZE = 'optimize';
    public const POLICY_STRICT_R1 = 'strict-r1';

    public function __construct(
        public readonly int $bracketSize = 64,
        public readonly ?int $seedCount = null,
        public readonly string $policy = self::POLICY_STRICT_R1,
        public readonly int $maxAttempts = 24,
        public readonly int $nodeBudget = 12000,
        public readonly int $maxSolutionsPerAttempt = 6,
        public readonly int $swapMax = 160,
        public readonly ?int $masterSeed = null,
        public readonly ?int $targetEarlyRounds = 1,
        public readonly ?array $seedPlayerIds = null,
        public readonly string $tournamentName = 'Tennis Tournament',
    ) {
    }

    public static function fromArray(array $c): self
    {
        $policy = (string) ($c['policy'] ?? self::POLICY_STRICT_R1);
        if (!in_array($policy, [self::POLICY_OPTIMIZE, self::POLICY_STRICT_R1], true)) {
            throw new DrawException("未知 policy: {$policy}");
        }
        return new self(
            bracketSize: (int) ($c['bracketSize'] ?? $c['bracket_size'] ?? 64),
            seedCount: isset($c['seedCount']) ? (int) $c['seedCount'] : (isset($c['seed_count']) ? (int) $c['seed_count'] : null),
            policy: $policy,
            maxAttempts: (int) ($c['maxAttempts'] ?? $c['max_attempts'] ?? 24),
            nodeBudget: (int) ($c['nodeBudget'] ?? $c['node_budget'] ?? 12000),
            maxSolutionsPerAttempt: (int) ($c['maxSolutionsPerAttempt'] ?? 6),
            swapMax: (int) ($c['swapMax'] ?? 160),
            masterSeed: isset($c['seed']) ? (int) $c['seed'] : (isset($c['masterSeed']) ? (int) $c['masterSeed'] : null),
            // Explicit null means "run every attempt, no early target".
            targetEarlyRounds: array_key_exists('targetEarlyRounds', $c) && $c['targetEarlyRounds'] !== null
                ? (int) $c['targetEarlyRounds']
                : (array_key_exists('targetEarlyRounds', $c) ? null : 1),
            seedPlayerIds: isset($c['seedPlayerIds']) ? array_map('strval', (array) $c['seedPlayerIds']) : null,
            tournamentName: (string) ($c['tournamentName'] ?? $c['tournament_name'] ?? 'Tennis Tournament'),
        );
    }

    /** Default seed count: 1/4 of the bracket, capped at 32, never below 2. */
    public function resolvedSeedCount(): int
    {
        if ($this->seedCount !== null) {
            return $this->seedCount;
        }
        $n = $this->bracketSize;
        $quarter = (int) (2 ** floor(log($n / 4, 2)));
        $s = max(2, min(32, $quarter));
        // Keep it a power of two and within the bracket.
        $s = (int) (2 ** floor(log($s, 2)));
        return min($s, $n);
    }
}
