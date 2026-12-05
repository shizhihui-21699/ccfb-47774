<?php

declare(strict_types=1);

namespace TennisDraw\Model;

use TennisDraw\DrawException;

/**
 * 一次抽签请求：赛事信息 + 正赛名单（含各身份批次）+ 可选的幸运落败者候选池 + 配置。
 */
final class DrawRequest
{
    /**
     * @param Player[] $players 进入正赛签表的全部选手（direct/qualifier/lucky_loser）
     * @param Player[] $luckyLoserPool 幸运落败者候选池（用于赛后替补流程，不参与本次落位）
     */
    public function __construct(
        public readonly string $eventName,
        public readonly DrawConfig $config,
        public readonly array $players,
        public readonly array $luckyLoserPool = [],
        public readonly ?string $seed = null,
        public readonly ?string $eventId = null,
    ) {
        if ($this->eventName === '') {
            throw new DrawException('赛事名称不能为空', 'BAD_REQUEST');
        }
        $ids = [];
        foreach ($this->players as $p) {
            if (!$p instanceof Player) {
                throw new DrawException('players 必须全部是 Player 实例', 'BAD_REQUEST');
            }
            if (isset($ids[$p->id])) {
                throw new DrawException("选手 id 重复: {$p->id}", 'DUPLICATE_PLAYER');
            }
            $ids[$p->id] = true;
        }
        foreach ($this->luckyLoserPool as $p) {
            if (!$p instanceof Player) {
                throw new DrawException('luckyLoserPool 必须全部是 Player 实例', 'BAD_REQUEST');
            }
        }
        if ($this->seed !== null && !preg_match('/^[0-9a-f]{32}$/', strtolower($this->seed))) {
            throw new DrawException('指定种子必须是 32 位十六进制字符串（测试/复现用）', 'BAD_SEED');
        }
    }

    /**
     * 从 HTTP/JSON 数组构造。
     * 形如：
     * {
     *   "eventName": "2026 城市网球公开赛",
     *   "eventId": "evt-001",
     *   "seed": "可选 32hex",
     *   "config": {"drawSize": 32, "seedCount": 8, "targetProtectionDepth": 1},
     *   "players": [{"id":"p1","name":"...","country":"CHN","ranking":12,"role":"direct"}],
     *   "luckyLoserPool": [ ... ]
     * }
     */
    public static function fromArray(array $a): self
    {
        $players = array_map(
            static fn (array $p) => Player::fromArray($p),
            $a['players'] ?? []
        );
        $llPool = array_map(
            static fn (array $p) => Player::fromArray($p),
            $a['luckyLoserPool'] ?? $a['luckyLoser'] ?? []
        );
        return new self(
            eventName: (string) ($a['eventName'] ?? $a['event'] ?? ''),
            config: DrawConfig::fromArray($a['config'] ?? $a['draw'] ?? []),
            players: $players,
            luckyLoserPool: $llPool,
            seed: isset($a['seed']) ? (string) $a['seed'] : null,
            eventId: isset($a['eventId']) ? (string) $a['eventId'] : null,
        );
    }

    /** 规范化输入快照（按 id 排序），保证复现时输入顺序不影响结果。 */
    public function normalizedPlayers(): array
    {
        $players = $this->players;
        usort($players, static fn (Player $a, Player $b) => strcmp($a->id, $b->id));
        return $players;
    }

    public function toArray(): array
    {
        return [
            'eventId' => $this->eventId,
            'eventName' => $this->eventName,
            'seed' => $this->seed,
            'config' => $this->config->toArray(),
            'players' => array_map(static fn (Player $p) => $p->toArray(), $this->normalizedPlayers()),
            'luckyLoserPool' => array_map(static fn (Player $p) => $p->toArray(), $this->luckyLoserPool),
        ];
    }
}
