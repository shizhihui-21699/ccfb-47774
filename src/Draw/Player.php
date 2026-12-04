<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * A participant in the draw.
 *
 * entryType:
 *  - direct         : main-draw entry accepted on ranking (includes wildcards)
 *  - qualifier      : came through qualifying (position drawn in a separate pool)
 *  - lucky_loser    : lucky loser (separate pool)
 *
 * ranking is the ATP/WTA-style numeric ranking at the cutoff; smaller is better.
 * null means "no ranking" (sorted after all ranked players).
 */
final class Player
{
    public const DIRECT = 'direct';
    public const QUALIFIER = 'qualifier';
    public const LUCKY_LOSER = 'lucky_loser';

    public const TYPES = [self::DIRECT, self::QUALIFIER, self::LUCKY_LOSER];

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $country,
        public readonly ?int $ranking = null,
        public readonly string $entryType = self::DIRECT,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $type = (string) ($d['entryType'] ?? $d['type'] ?? self::DIRECT);
        if (!in_array($type, self::TYPES, true)) {
            $pid = $d['id'] ?? '?';
            throw new DrawException("玩家 {$pid} 的 entryType 非法: {$type}");
        }
        $ranking = isset($d['ranking']) && $d['ranking'] !== null ? (int) $d['ranking'] : null;
        return new self(
            id: (string) ($d['id'] ?? ''),
            name: (string) ($d['name'] ?? ($d['id'] ?? '?')),
            country: strtoupper((string) ($d['country'] ?? '')),
            ranking: $ranking,
            entryType: $type,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'country' => $this->country,
            'ranking' => $this->ranking,
            'entryType' => $this->entryType,
        ];
    }

    /** Ranking comparator: better (smaller) rank first; unranked last; id tie-break for determinism. */
    public static function compareRanking(self $a, self $b): int
    {
        $ra = $a->ranking ?? PHP_INT_MAX;
        $rb = $b->ranking ?? PHP_INT_MAX;
        if ($ra === $rb) {
            return $a->id <=> $b->id;
        }
        return $ra <=> $rb;
    }
}
