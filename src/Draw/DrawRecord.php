<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * 一次抽签的完整不可变记录（可 JSON 持久化、可复现、可校验）。
 *
 * 记录包含：
 * - seed：主 RNG 种子（32 hex），配合 request/config 可逐位复现；
 * - request：规范化后的输入快照；
 * - assignment：最终签位（含种子序号、阶段、轮空信息）；
 * - phases：每个抽签阶段的流种子与结果；
 * - ladder：保护深度阶梯的尝试/放宽记录（回溯证据）；
 * - optimization：同国交换优化前后代价与交换日志；
 * - cost：最终同国相遇轮次向量；
 * - checksum：核心结果的 sha256，防篡改。
 */
final class DrawRecord
{
    public const SCHEMA = 'tennis-draw/1';

    public function __construct(
        public readonly string $id,
        public readonly string $schema,
        public readonly ?string $eventId,
        public readonly string $eventName,
        public readonly string $seed,
        public readonly string $createdAt,
        public readonly array $request,
        public readonly array $config,
        public readonly array $entries,
        public readonly array $assignment,
        public readonly array $byes,
        public readonly array $cost,
        public readonly array $phases,
        public readonly array $ladder,
        public readonly array $policy,
        public readonly ?array $optimization,
        public readonly string $checksum,
        public readonly ?string $redrawOf = null,
        public readonly string $mode = 'one-shot',
    ) {
    }

    /**
     * 计算核心结果校验和。核心 = 配置 + 规范化名单 + 按槽位排序的（槽位,选手,种子序号）。
     */
    public static function computeChecksum(array $config, array $entries, array $assignmentCore): string
    {
        $canonical = json_encode(
            [
                'schema' => self::SCHEMA,
                'config' => $config,
                'entries' => $entries,
                'assignment' => $assignmentCore,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        return hash('sha256', $canonical);
    }

    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'id' => $this->id,
            'eventId' => $this->eventId,
            'eventName' => $this->eventName,
            'seed' => $this->seed,
            'createdAt' => $this->createdAt,
            'mode' => $this->mode,
            'redrawOf' => $this->redrawOf,
            'request' => $this->request,
            'config' => $this->config,
            'entries' => $this->entries,
            'assignment' => $this->assignment,
            'byes' => $this->byes,
            'cost' => $this->cost,
            'phases' => $this->phases,
            'ladder' => $this->ladder,
            'policy' => $this->policy,
            'optimization' => $this->optimization,
            'checksum' => $this->checksum,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            id: (string) ($a['id'] ?? ''),
            schema: (string) ($a['schema'] ?? self::SCHEMA),
            eventId: $a['eventId'] ?? null,
            eventName: (string) ($a['eventName'] ?? ''),
            seed: (string) ($a['seed'] ?? ''),
            createdAt: (string) ($a['createdAt'] ?? ''),
            request: $a['request'] ?? [],
            config: $a['config'] ?? [],
            entries: $a['entries'] ?? [],
            assignment: $a['assignment'] ?? [],
            byes: $a['byes'] ?? [],
            cost: $a['cost'] ?? [],
            phases: $a['phases'] ?? [],
            ladder: $a['ladder'] ?? [],
            policy: $a['policy'] ?? [],
            optimization: $a['optimization'] ?? null,
            checksum: (string) ($a['checksum'] ?? ''),
            redrawOf: $a['redrawOf'] ?? null,
            mode: (string) ($a['mode'] ?? 'one-shot'),
        );
    }

    /** 重新计算校验和并与记录中的比对。 */
    public function checksumMatches(): bool
    {
        $core = array_map(
            static fn (array $row) => [
                'slot' => $row['slot'],
                'playerId' => $row['playerId'] ?? null,
                'seedRank' => $row['seedRank'] ?? null,
                'byeRecipientPlayerId' => $row['byeRecipientPlayerId'] ?? null,
            ],
            $this->assignment
        );
        usort($core, static fn (array $a, array $b) => $a['slot'] <=> $b['slot']);
        $expected = self::computeChecksum($this->config, $this->entries, $core);
        return hash_equals($expected, $this->checksum);
    }
}
