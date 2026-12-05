<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\DrawException;
use TennisDraw\Model\Player;

/**
 * 抽签过程中的可变分配状态：槽位 -> 选手、轮空标记、槽位所属批次/优化类。
 *
 * 批次求解器只把它当作“已落位前缀”读取；真正的试探分配在求解器内部完成，
 * 成功后才通过 applyBatch() 一次性提交，保证回溯不会留下脏状态。
 */
final class AssignmentState
{
    /** @var array<int,string> 已占槽位 0-based => playerId */
    public array $slotPlayer = [];

    /** @var array<string,int> playerId => 槽位 */
    public array $playerSlot = [];

    /** @var array<int,string> 轮空槽位 => 获得轮空的选手 id（其首轮搭档） */
    public array $byeMarker = [];

    /** @var array<int,string> 槽位 => 优化交换类 id（同批/同档才可互换） */
    public array $slotClass = [];

    /** @var array<int,string> 槽位 => 抽签阶段 id（审计） */
    public array $slotPhase = [];

    /** @var array<string,int> 种子选手 id => 种子序号（1-based） */
    public array $seedRankByPlayer = [];

    /** @var array<string,true> 获得轮空的选手 id（排名前 B） */
    public array $byeRecipientIds = [];

    /** @var array<string,Player> */
    public array $playersById = [];

    /** @var array<string,string> playerId => country */
    public array $countryByPlayer = [];

    public function __construct(public readonly BracketGeometry $geo, array $players)
    {
        foreach ($players as $p) {
            $this->playersById[$p->id] = $p;
            $this->countryByPlayer[$p->id] = $p->country;
        }
    }

    public function countryOf(string $playerId): string
    {
        return $this->countryByPlayer[$playerId] ?? '';
    }

    public function playerAt(int $slot): ?string
    {
        return $this->slotPlayer[$slot] ?? null;
    }

    public function isSlotFree(int $slot): bool
    {
        return !isset($this->slotPlayer[$slot]) && !isset($this->byeMarker[$slot]);
    }

    /**
     * 提交一个批次的结果。
     *
     * @param array<string,int> $assignments playerId => slot
     */
    public function applyBatch(array $assignments, string $classId, string $phaseId, ?array $seedRanks = null): void
    {
        foreach ($assignments as $pid => $slot) {
            if (isset($this->slotPlayer[$slot])) {
                throw new DrawException("槽位 {$slot} 已被占用，提交失败", 'STATE_CONFLICT');
            }
            if (isset($this->byeMarker[$slot])) {
                throw new DrawException("槽位 {$slot} 是轮空位，不能放入选手", 'STATE_CONFLICT');
            }
            $this->slotPlayer[$slot] = $pid;
            $this->playerSlot[$pid] = $slot;
            $this->slotClass[$slot] = $classId;
            $this->slotPhase[$slot] = $phaseId;
            if ($seedRanks !== null && isset($seedRanks[$pid])) {
                $this->seedRankByPlayer[$pid] = $seedRanks[$pid];
            }
        }
    }

    /** 标记轮空槽（该槽为空，其首轮搭档是获得轮空的选手）。 */
    public function markBye(int $byeSlot, string $recipientId): void
    {
        if (isset($this->slotPlayer[$byeSlot])) {
            throw new DrawException('轮空槽不能已放置选手', 'STATE_CONFLICT');
        }
        $this->byeMarker[$byeSlot] = $recipientId;
    }

    /** 优化器交换两个已占槽的选手（槽位的 class/phase 标签留在槽上）。 */
    public function swapPlayers(int $sa, int $sb): void
    {
        $pa = $this->slotPlayer[$sa] ?? null;
        $pb = $this->slotPlayer[$sb] ?? null;
        if ($pa === null || $pb === null) {
            throw new DrawException('交换的两个槽位都必须有选手', 'SWAP_FAILED');
        }
        $this->slotPlayer[$sa] = $pb;
        $this->slotPlayer[$sb] = $pa;
        $this->playerSlot[$pa] = $sb;
        $this->playerSlot[$pb] = $sa;

        // 若被交换槽是某个轮空对的选手侧，轮空标记（在搭档空槽上）的获得者
        // 必须同步为新入驻该选手侧的人，保持“轮空槽 ↔ 其搭档选手”一致。
        foreach ([$sa, $sb] as $s) {
            $byeSlot = $this->geo->pairPartner($s);
            if (isset($this->byeMarker[$byeSlot])) {
                $this->byeMarker[$byeSlot] = $this->slotPlayer[$s];
            }
        }
    }

    /** @return array<int,string> 全部槽位 -> 选手 id（含轮空槽不在内） */
    public function occupiedMap(): array
    {
        return $this->slotPlayer;
    }

    /** 深拷贝当前分配快照（供优化器随机重启后回到全局最优；轮空标记也要一起回滚）。 */
    public function snapshot(): array
    {
        return [
            'slotPlayer' => $this->slotPlayer,
            'playerSlot' => $this->playerSlot,
            'byeMarker' => $this->byeMarker,
        ];
    }

    /** 恢复快照。 */
    public function restore(array $snapshot): void
    {
        $this->slotPlayer = $snapshot['slotPlayer'];
        $this->playerSlot = $snapshot['playerSlot'];
        $this->byeMarker = $snapshot['byeMarker'];
    }

    /**
     * 优化器的可交换类键：只有同类槽位之间的交换不破坏种子档位/轮空配对/批次语义。
     * - 种子档：按阶段档 + 是否轮空获得者细分（跨轮空角色交换会破坏轮空结构）；
     * - 其它批次：使用提交时的 classId（field-bye / role:direct / role:qualifier ...）。
     */
    public function swapKey(int $slot): string
    {
        $phase = $this->slotPhase[$slot] ?? '';
        $pid = $this->slotPlayer[$slot] ?? '';
        // 1/2 号固定种子：每个固定槽单独成类（组大小恒为 1），优化器永远不能移动它们
        if ($phase === 'seed-fixed') {
            return 'fixed-slot-' . $slot;
        }
        if (str_starts_with($phase, 'seed-tier-')) {
            $bye = isset($this->byeRecipientIds[$pid]) ? 'bye' : 'play';
            return $phase . ':' . $bye;
        }
        return $this->slotClass[$slot] ?? $phase;
    }
}
