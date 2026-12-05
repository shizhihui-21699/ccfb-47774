<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedPlacement;
use TennisDraw\DrawException;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\DrawRequest;
use TennisDraw\Model\EntryRole;
use TennisDraw\Model\Player;
use TennisDraw\Random\Rng;
use TennisDraw\Random\SecureSeed;
use TennisDraw\Random\XorShiftRng;
use TennisDraw\Storage\DrawRepository;

/**
 * 抽签服务门面：一次性完成“定种 → 种子档位抽签 → 轮空配对 → 各批次分抽
 * （直接/资格赛/幸运落败）→ 同国优化 → 硬规则校验 → 审计记录”。
 *
 * 回溯有三个层级：
 * 1. {@see BatchAssigner} 批次内 MRV 完整回溯（无解即抛 InfeasibleDrawException）；
 * 2. 保护深度阶梯：目标 D 不可行时整条管线以新 RNG 子流在 D-1 重抽，直到 D=0；
 * 3. {@see StagedDrawSession} 仪式会话的检查点回滚与单阶段 nonce 重抽。
 *
 * 公平性：主种子来自 CSPRNG 并写入记录；所有随机数经 Rng 子流；
 * {@see replay()} 用记录种子重跑同一管线并比对校验和。
 */
final class DrawService
{
    public function __construct(private readonly ?DrawRepository $repository = null)
    {
    }

    /**
     * 执行一次抽签并持久化记录（若配置了仓库）。
     *
     * @param string|null $seed 显式主种子（测试/复现）；null 时取请求种子或 CSPRNG 新种子
     */
    public function generate(DrawRequest $request, ?string $seed = null, ?string $redrawOf = null): DrawRecord
    {
        $masterSeed = $seed ?? $request->seed ?? SecureSeed::hex();
        $root = new XorShiftRng($masterSeed);
        $outcome = $this->solve($request, $root);

        $record = $this->buildRecord($request, $masterSeed, $outcome, redrawOf: $redrawOf);
        if ($this->repository !== null) {
            $this->repository->save($record);
        }
        return $record;
    }

    /** 用记录中的种子与输入快照重跑，返回校验结果。 */
    public function replay(DrawRecord $record): array
    {
        $request = DrawRequest::fromArray($record->request);
        $root = new XorShiftRng($record->seed);
        $outcome = $this->solve($request, $root);
        $rebuilt = $this->buildRecord(
            $request, $record->seed, $outcome,
            redrawOf: $record->redrawOf, id: $record->id, createdAt: $record->createdAt, mode: $record->mode
        );

        $assignmentMatch = $this->assignmentMap($rebuilt) === $this->assignmentMap($record);
        return [
            'verified' => $rebuilt->checksum === $record->checksum && $assignmentMatch,
            'checksum' => $record->checksum,
            'expectedChecksum' => $rebuilt->checksum,
            'assignmentMatch' => $assignmentMatch,
            'depthAchieved' => $outcome['depthAchieved'] ?? null,
        ];
    }

    /** 仅校验记录自身校验和（不重跑）。 */
    public function verifyChecksum(DrawRecord $record): bool
    {
        return $record->checksumMatches();
    }

    /** 基于旧记录发起一次全新重抽（新 CSPRNG 主种子，独立结果）。 */
    public function redraw(DrawRecord $old, ?string $freshSeed = null): DrawRecord
    {
        $request = DrawRequest::fromArray($old->request);
        return $this->generate($request, $freshSeed ?? SecureSeed::hex(), redrawOf: $old->id);
    }

    /**
     * 抽签前的统一准备与校验：几何、排名、种子、轮空、档位计划。
     * 一次性管线与仪式会话共用。
     *
     * @return array<string,mixed>
     */
    public function prepare(DrawRequest $request): array
    {
        $config = $request->config;
        $players = $request->normalizedPlayers();
        $pCount = count($players);
        $s = $config->drawSize;

        if ($pCount === 0) {
            throw new DrawException('报名名单为空，无法抽签', 'EMPTY_ENTRIES');
        }
        if ($pCount > $s) {
            throw new DrawException("参赛人数 {$pCount} 超过签位总数 {$s}", 'TOO_MANY_PLAYERS');
        }
        $minPlayers = intdiv($s, 2);
        if ($pCount < $minPlayers) {
            $recommended = DrawConfig::recommendedSize($pCount);
            throw new DrawException(
                "参赛人数 {$pCount} 少于 {$s} 签的半数 {$minPlayers}：轮空数 B={$s}-{$pCount} 会超过首轮对数 {$minPlayers}，"
                . "“轮空只给排名最高者”无法在无空对的前提下表达。请把 drawSize 改为推荐值 {$recommended}（或增加报名人数）。",
                'TOO_FEW_PLAYERS'
            );
        }

        $geo = new BracketGeometry($s);
        $ranked = DrawValidator::rankedPlayers($players);
        $byeCount = $s - $pCount;
        $byeRecipients = array_slice($ranked, 0, $byeCount);
        $byeIds = [];
        foreach ($byeRecipients as $p) {
            $byeIds[$p->id] = true;
        }
        $seedCount = $config->effectiveSeedCount($pCount);
        $seedByRank = [];
        for ($r = 1; $r <= $seedCount; $r++) {
            $seedByRank[$r] = $ranked[$r - 1];
        }
        $tiers = SeedPlacement::tiers($geo, $seedCount);

        return compact(
            'request', 'config', 'players', 'pCount', 's', 'geo', 'ranked',
            'byeCount', 'byeRecipients', 'byeIds', 'seedCount', 'seedByRank', 'tiers'
        );
    }

    /**
     * 核心求解：保护深度阶梯 + 单管线。
     *
     * @return array<string,mixed>
     */
    public function solve(DrawRequest $request, Rng $root): array
    {
        $prep = $this->prepare($request);
        $config = $prep['config'];
        $geo = $prep['geo'];
        $players = $prep['players'];
        $ranked = $prep['ranked'];
        $byeCount = $prep['byeCount'];
        $byeIds = $prep['byeIds'];
        $seedCount = $prep['seedCount'];
        $seedByRank = $prep['seedByRank'];
        $tiers = $prep['tiers'];

        $startDepth = min($config->targetProtectionDepth, $geo->rounds);
        $ladder = [];
        $lastReason = '';

        for ($depth = $startDepth; $depth >= 0; $depth--) {
            // 必要条件预检：深度 D 区段共 S/2^D 个，每国至多 1 人 => 该国人数不得超过区段数
            if ($depth > 0) {
                $countryCounts = [];
                foreach ($players as $p) {
                    $countryCounts[$p->country] = ($countryCounts[$p->country] ?? 0) + 1;
                }
                $sections = $geo->sectionCountAtDepth($depth);
                $crowded = [];
                foreach ($countryCounts as $country => $n) {
                    if ($n > $sections) {
                        $crowded[] = "{$country} 有 {$n} 人 > 深度{$depth}区段数 {$sections}";
                    }
                }
                if ($crowded !== []) {
                    $ladder[] = [
                        'depth' => $depth,
                        'status' => 'failed',
                        'reason' => '同国人数超过保护区段容量，数学上不可行：' . implode('；', $crowded),
                    ];
                    continue;
                }
            }

            $attemptRng = $root->fork('attempt', $depth);
            try {
                $outcome = $this->runPipeline($prep, $depth, $attemptRng);
                $ladder[] = ['depth' => $depth, 'status' => 'success'];
                $outcome['ladder'] = $ladder;
                $outcome['depthAchieved'] = $depth;
                return $outcome;
            } catch (InfeasibleDrawException $e) {
                $ladder[] = ['depth' => $depth, 'status' => 'failed', 'reason' => $e->getMessage(), 'code' => $e->errorCode];
                $lastReason = $e->getMessage();
            }
        }

        throw new InfeasibleDrawException(
            "保护深度阶梯 D={$startDepth}..0 全部失败，最后原因：{$lastReason}",
            'LADDER_EXHAUSTED'
        );
    }

    /**
     * 单条抽签管线（一个保护深度尝试）。
     *
     * @param array<string,mixed> $prep {@see prepare()} 的产物
     * @return array<string,mixed>
     */
    private function runPipeline(array $prep, int $depth, Rng $rng): array
    {
        /** @var DrawConfig $config */
        $config = $prep['config'];
        /** @var BracketGeometry $geo */
        $geo = $prep['geo'];
        /** @var Player[] $players */
        $players = $prep['players'];
        /** @var Player[] $ranked */
        $ranked = $prep['ranked'];
        $byeCount = $prep['byeCount'];
        /** @var array<string,true> $byeIds */
        $byeIds = $prep['byeIds'];
        $seedCount = $prep['seedCount'];
        /** @var array<int,Player> $seedByRank */
        $seedByRank = $prep['seedByRank'];
        /** @var \TennisDraw\Bracket\SeedTier[] $tiers */
        $tiers = $prep['tiers'];

        $state = new AssignmentState($geo, $players);
        $state->byeRecipientIds = $byeIds;
        $phases = [];
        $totalNodes = 0;

        // 阶段 1a：1/2 号种子固定
        $fixedTiers = array_filter($tiers, static fn ($t) => $t->fixed);
        if ($fixedTiers !== []) {
            $result = StagePlacer::placeFixedSeeds(
                array_values($fixedTiers), $seedByRank, $state, $byeIds, $geo
            );
            StagePlacer::commit($state, $result);
            $phases[] = $result->trace;
        }

        // 阶段 1b：随机种子档位
        foreach ($tiers as $tier) {
            if ($tier->fixed) {
                continue;
            }
            $stream = $rng->fork('seed-tier-' . $tier->id);
            $result = StagePlacer::placeSeedTier(
                $tier, $seedByRank, $state, $byeIds, $geo, $stream, $config
            );
            $totalNodes += $result->nodes;
            StagePlacer::commit($state, $result);
            $phases[] = $result->trace;
        }

        // 阶段 2：非种子轮空获得者
        if ($seedCount < $byeCount) {
            $stream = $rng->fork('field-bye');
            $result = StagePlacer::placeByeField(
                $ranked, $seedCount, $byeCount, $state, $byeIds, $geo, $stream, $config, $depth
            );
            $totalNodes += $result->nodes;
            StagePlacer::commit($state, $result);
            $phases[] = $result->trace;
        }

        // 阶段 3：身份批次分抽
        foreach ($this->orderedRoles($config->roleOrder, $players) as $role) {
            $stream = $rng->fork('role-' . $role);
            $result = StagePlacer::placeRoleBatch(
                $role, $players, $state, $geo, $stream, $config, $depth
            );
            if ($result->assignments === []) {
                continue;
            }
            $totalNodes += $result->nodes;
            StagePlacer::commit($state, $result);
            $phases[] = $result->trace;
        }

        // 硬规则校验
        $errors = DrawValidator::validate($state, $this->requestFromPrep($prep), $config, $geo, $tiers, $byeIds);
        if ($errors !== []) {
            throw new DrawException('签表硬规则校验失败：' . implode('；', $errors), 'VALIDATION_FAILED');
        }

        $costBefore = SeparationCost::vector($geo, $state->slotPlayer, $state->countryByPlayer);

        $optimization = null;
        if ($config->optimize) {
            $optRng = $rng->fork('optimize');
            $report = SwapOptimizer::optimize(
                $state, $geo, $optRng, $config->optimizerPasses, $config->optimizerRestarts
            );
            $optimization = $report->toArray();

            // 优化只允许在等价类内交换；再做一次硬规则校验兜底
            $postErrors = DrawValidator::validate($state, $this->requestFromPrep($prep), $config, $geo, $tiers, $byeIds);
            if ($postErrors !== []) {
                throw new DrawException('优化后签表硬规则校验失败：' . implode('；', $postErrors), 'VALIDATION_FAILED');
            }
        }

        return [
            'state' => $state,
            'cost' => SeparationCost::vector($geo, $state->slotPlayer, $state->countryByPlayer),
            'costBeforeOptimization' => $costBefore,
            'phases' => $phases,
            'optimization' => $optimization,
            'depth' => $depth,
            'nodes' => $totalNodes,
            'ladder' => [],
        ];
    }

    /**
     * 校验器需要 DrawRequest；管线内我们只有 prepare 产物。这里用一个轻量重建：
     * 由 prepare 不持有 request 引用，故在 solve/generate 路径把 request 放进 prep。
     */
    private function requestFromPrep(array $prep): DrawRequest
    {
        return $prep['request'];
    }

    /**
     * 批次顺序：配置中的 roleOrder 优先；名单里存在但未列入的角色按标准顺序补在末尾。
     *
     * @param string[] $configured
     * @param Player[] $players
     * @return string[]
     */
    public function orderedRoles(array $configured, array $players): array
    {
        $present = [];
        foreach ($players as $p) {
            $present[$p->role] = true;
        }
        $order = array_values(array_unique(array_filter($configured, static fn ($r) => isset($present[$r]))));
        foreach (EntryRole::ALL as $role) {
            if (isset($present[$role]) && !in_array($role, $order, true)) {
                $order[] = $role;
            }
        }
        return $order;
    }

    /**
     * 由求解产物构建审计记录（会话 finalize 也复用）。
     *
     * @param array<string,mixed> $outcome
     */
    public function buildRecord(
        DrawRequest $request,
        string $seed,
        array $outcome,
        ?string $redrawOf = null,
        ?string $id = null,
        ?string $createdAt = null,
        string $mode = 'one-shot',
    ): DrawRecord {
        /** @var AssignmentState $state */
        $state = $outcome['state'];
        $geo = $state->geo;
        $config = $request->config;

        $assignmentRows = [];
        $core = [];
        for ($s = 0; $s < $geo->size; $s++) {
            if (isset($state->slotPlayer[$s])) {
                $pid = $state->slotPlayer[$s];
                $p = $state->playersById[$pid];
                $seedRank = $state->seedRankByPlayer[$pid] ?? null;
                $assignmentRows[] = [
                    'slot' => $s,
                    'position' => $s + 1,
                    'playerId' => $pid,
                    'name' => $p->name,
                    'country' => $p->country,
                    'ranking' => $p->ranking,
                    'role' => $p->role,
                    'roleLabel' => EntryRole::label($p->role),
                    'seedRank' => $seedRank,
                    'phase' => $state->slotPhase[$s] ?? null,
                    'swapClass' => $state->swapKey($s),
                    'byeRecipient' => isset($state->byeRecipientIds[$pid]),
                    'bye' => false,
                ];
                $core[] = ['slot' => $s, 'playerId' => $pid, 'seedRank' => $seedRank, 'byeRecipientPlayerId' => null];
            } else {
                $recipientId = $state->byeMarker[$s] ?? null;
                $recipient = $recipientId !== null ? ($state->playersById[$recipientId] ?? null) : null;
                $assignmentRows[] = [
                    'slot' => $s,
                    'position' => $s + 1,
                    'playerId' => null,
                    'bye' => true,
                    'byeRecipientPlayerId' => $recipientId,
                    'byeRecipientName' => $recipient?->name,
                    'byeRecipientCountry' => $recipient?->country,
                    'byeRecipientSeedRank' => $recipientId !== null ? ($state->seedRankByPlayer[$recipientId] ?? null) : null,
                    'partnerPosition' => $geo->pairPartner($s) + 1,
                ];
                $core[] = ['slot' => $s, 'playerId' => null, 'seedRank' => null, 'byeRecipientPlayerId' => $recipientId];
            }
        }

        $byes = [];
        foreach ($state->byeMarker as $byeSlot => $recipientId) {
            $recipient = $state->playersById[$recipientId];
            $recipientSlot = $state->playerSlot[$recipientId];
            $byes[] = [
                'byeSlot' => $byeSlot,
                'byePosition' => $byeSlot + 1,
                'playerId' => $recipientId,
                'playerName' => $recipient->name,
                'country' => $recipient->country,
                'ranking' => $recipient->ranking,
                'seedRank' => $state->seedRankByPlayer[$recipientId] ?? null,
                'recipientSlot' => $recipientSlot,
                'recipientPosition' => $recipientSlot + 1,
            ];
        }
        usort($byes, static fn (array $a, array $b) => $a['byeSlot'] <=> $b['byeSlot']);

        $requestArray = $request->toArray();
        $configArray = $config->toArray();
        $entries = $requestArray['players'];
        $checksum = DrawRecord::computeChecksum($configArray, $entries, $core);

        $depthAchieved = $outcome['depthAchieved'] ?? $outcome['depth'] ?? $config->targetProtectionDepth;
        $ladder = $outcome['ladder'] ?? [];
        if ($mode === 'staged' && $ladder === []) {
            $ladder = [['depth' => $depthAchieved, 'status' => 'success', 'note' => '仪式会话分步完成；回滚/重抽由会话检查点机制处理']];
        }

        $policy = [
            'seedStructureHard' => true,
            'seedPlacement' => '1/2号固定两端；3/4在两半区中央指定位置均匀随机；后续档位在递归区段集合内均匀随机',
            'seedDrawFairness' => '档内随机分配（MRV-CSP 的合法值均匀洗牌）；主种子 CSPRNG 生成并记录，阶段子流确定性派生，可复现',
            'byeRule' => '轮空数 B=drawSize-人数，只发给排名前 B 选手；轮空位是其首轮搭档；禁止首轮双轮空',
            'batchSeparation' => '资格赛与幸运落败者在独立阶段、独立 RNG 子流抽位',
            'countryObjective' => '字典序最小化同国选手最早相遇轮次向量 c1..ck（先首轮、再次轮……）',
            'protectionDepthTarget' => $config->targetProtectionDepth,
            'protectionDepthAchieved' => $depthAchieved,
            'tradeoff' => '种子档位区段是硬规则，同国回避不得使种子跨档/跨区段；冲突时种子结构与轮空规则优先，'
                . '引擎在合法空间内通过 CSP 保护约束（深度阶梯放宽并记录）与同等价类交换优化尽量分开同国选手',
            'backtracking' => '批次内 MRV 完整回溯；保护深度不可行时整管线以新子流阶梯重抽；仪式会话支持检查点回滚与单阶段 nonce 重抽',
            'mode' => $mode,
        ];

        return new DrawRecord(
            id: $id ?? ('draw_' . bin2hex(random_bytes(8))),
            schema: DrawRecord::SCHEMA,
            eventId: $request->eventId,
            eventName: $request->eventName,
            seed: $seed,
            createdAt: $createdAt ?? (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            request: $requestArray,
            config: $configArray,
            entries: $entries,
            assignment: $assignmentRows,
            byes: $byes,
            cost: $outcome['cost'] ?? SeparationCost::vector($geo, $state->slotPlayer, $state->countryByPlayer),
            phases: $outcome['phases'] ?? [],
            ladder: $ladder,
            policy: $policy,
            optimization: $outcome['optimization'] ?? null,
            checksum: $checksum,
            redrawOf: $redrawOf,
            mode: $mode,
        );
    }

    /**
     * @param DrawRecord|array $record
     * @return array<int,array{playerId:?string,bye:?string,seedRank:?int}>
     */
    private function assignmentMap(DrawRecord|array $record): array
    {
        $rows = $record instanceof DrawRecord ? $record->assignment : $record['assignment'];
        $map = [];
        foreach ($rows as $row) {
            $map[$row['slot']] = [
                'playerId' => $row['playerId'] ?? null,
                'bye' => $row['byeRecipientPlayerId'] ?? null,
                'seedRank' => $row['seedRank'] ?? null,
            ];
        }
        ksort($map);
        return $map;
    }
}
