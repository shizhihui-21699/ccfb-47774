<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\DrawException;
use TennisDraw\Model\DrawRequest;
use TennisDraw\Random\SecureSeed;
use TennisDraw\Random\XorShiftRng;

/**
 * 仪式化分步抽签会话（供裁判现场逐档抽签 + 回溯重抽）。
 *
 * 状态全部是可 JSON 序列化的数组，因此可以在 PHP 无状态请求之间经
 * {@see \TennisDraw\Storage\DrawRepository::saveSession()} 持久化。
 *
 * 回溯语义：
 * - 每个已完成阶段都是一个检查点（drawn 列表的前缀）；
 * - rollbackTo(stageId) 丢弃该阶段及其后所有结果，回到该阶段之前；
 * - 再次 next() 时该阶段使用 nonce 递增的全新 RNG 子流——
 *   重抽不是“复用旧随机数换个结果”，而是一次独立的均匀随机抽签，公平性不受回溯影响；
 * - redrawLast() 是“回滚最后一个阶段并立即用新流重抽”的便捷操作，全过程写入 redrawLog。
 */
final class StagedDrawSession
{
    public function __construct(private array $data)
    {
    }

    public static function start(DrawRequest $request, ?string $seed = null, ?string $id = null): self
    {
        $service = new DrawService();
        $prep = $service->prepare($request);
        $seed = $seed ?? $request->seed ?? SecureSeed::hex();

        $plan = [];
        $fixed = array_filter($prep['tiers'], static fn ($t) => $t->fixed);
        if ($fixed !== []) {
            $plan[] = ['id' => 'seed-fixed', 'kind' => 'fixed', 'title' => '1/2号种子固定在签表两端'];
        }
        foreach ($prep['tiers'] as $tier) {
            if ($tier->fixed) {
                continue;
            }
            $plan[] = [
                'id' => 'seed-tier-' . $tier->id,
                'kind' => 'seed-tier',
                'tierId' => $tier->id,
                'title' => $tier->label(),
            ];
        }
        if ($prep['seedCount'] < $prep['byeCount']) {
            $plan[] = ['id' => 'field-bye', 'kind' => 'bye-field', 'title' => '轮空名额落位（排名最高的非种子）'];
        }
        // 种子阶段消耗排名 1..K，轮空批次消耗 K+1..B；角色批次只处理排名 > max(K,B) 的剩余选手
        $consumedTop = max($prep['seedCount'], $prep['byeCount']);
        $rankOfPid = [];
        foreach ($prep['ranked'] as $idx => $p) {
            $rankOfPid[$p->id] = $idx + 1;
        }
        foreach ($service->orderedRoles($request->config->roleOrder, $prep['players']) as $role) {
            $hasRemaining = false;
            foreach ($prep['players'] as $p) {
                if ($p->role === $role && ($rankOfPid[$p->id] ?? PHP_INT_MAX) > $consumedTop) {
                    $hasRemaining = true;
                    break;
                }
            }
            if ($hasRemaining) {
                $plan[] = ['id' => 'role-' . $role, 'kind' => 'role', 'role' => $role, 'title' => \TennisDraw\Model\EntryRole::label($role) . '位置另抽'];
            }
        }

        return new self([
            'id' => $id ?? ('sess_' . bin2hex(random_bytes(8))),
            'createdAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'seed' => $seed,
            'request' => $request->toArray(),
            'plan' => $plan,
            'drawn' => [],
            'nonces' => [],
            'redrawLog' => [],
            'finalRecordId' => null,
        ]);
    }

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function id(): string
    {
        return $this->data['id'];
    }

    public function seed(): string
    {
        return $this->data['seed'];
    }

    public function request(): DrawRequest
    {
        return DrawRequest::fromArray($this->data['request']);
    }

    /** 会话进度视图（API/CLI 展示用）。 */
    public function status(): array
    {
        $plan = $this->data['plan'];
        $drawn = $this->data['drawn'];
        $next = count($drawn);
        return [
            'id' => $this->id(),
            'seed' => $this->seed(),
            'createdAt' => $this->data['createdAt'],
            'plan' => $plan,
            'drawn' => array_map(static fn (array $r) => [
                'phaseId' => $r['phaseId'],
                'trace' => $r['trace'] ?? null,
                'nonce' => $r['nonce'] ?? 0,
                'assignmentCount' => count($r['assignments'] ?? []),
                'nodes' => $r['nodes'] ?? 0,
            ], $drawn),
            'nextStage' => $plan[$next] ?? null,
            'complete' => $next >= count($plan),
            'redrawLog' => $this->data['redrawLog'],
            'finalRecordId' => $this->data['finalRecordId'],
        ];
    }

    /** 绘制下一个阶段；返回该阶段的 StageResult 数组。无解时抛 InfeasibleDrawException 且不改变进度。 */
    public function next(): array
    {
        $plan = $this->data['plan'];
        $idx = count($this->data['drawn']);
        if ($idx >= count($plan)) {
            throw new DrawException('所有阶段均已完成，请调用 finalize 生成抽签记录', 'SESSION_COMPLETE');
        }
        $item = $plan[$idx];
        $request = $this->request();
        $service = new DrawService();
        $prep = $service->prepare($request);
        $state = $this->rebuildState($prep);

        $nonce = (int) ($this->data['nonces'][$item['id']] ?? 0);
        $root = new XorShiftRng($this->seed());
        $stream = $root->fork('stage-' . $item['id'], $nonce);

        $result = $this->drawItem($item, $prep, $state, $stream);
        StagePlacer::commit($state, $result); // 先在本地验证可提交（含校验），再持久化进度

        $row = $result->toArray();
        $row['nonce'] = $nonce;
        $this->data['drawn'][] = $row;
        $this->data['nonces'][$item['id']] = $nonce + 1;
        return $row;
    }

    /** 回滚到指定阶段之前（该阶段及其后全部丢弃）。 */
    public function rollbackTo(string $stageId): array
    {
        $drawn = $this->data['drawn'];
        $idx = null;
        foreach ($drawn as $i => $row) {
            if (($row['phaseId'] ?? '') === $stageId) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new DrawException("阶段 {$stageId} 不在已完成列表中，无法回滚", 'ROLLBACK_TARGET_NOT_FOUND');
        }
        $removed = array_slice($drawn, $idx);
        $this->data['drawn'] = array_slice($drawn, 0, $idx);
        $this->data['redrawLog'][] = [
            'at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'action' => 'rollback',
            'toStage' => $stageId,
            'removedStages' => array_map(static fn ($r) => $r['phaseId'] ?? '?', $removed),
        ];
        return $this->status();
    }

    /** 回滚最后一个阶段并用新 RNG 子流立即重抽。 */
    public function redrawLast(): array
    {
        if ($this->data['drawn'] === []) {
            throw new DrawException('还没有已完成的阶段可重抽', 'NOTHING_TO_REDRAW');
        }
        $last = array_pop($this->data['drawn']);
        $stageId = $last['phaseId'] ?? '?';
        $this->data['redrawLog'][] = [
            'at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'action' => 'redraw-last',
            'stage' => $stageId,
            'previousStreamSeed' => $last['trace']['rngStreamSeed'] ?? null,
            'previousNonce' => $last['nonce'] ?? 0,
        ];
        return $this->next();
    }

    /** 全部阶段完成后：校验 + 同国优化 + 生成正式 DrawRecord（可选持久化到仓库）。 */
    public function finalize(DrawService $service, ?\TennisDraw\Storage\DrawRepository $repository = null): DrawRecord
    {
        if (!$this->status()['complete']) {
            throw new DrawException('尚有抽签阶段未完成，不能生成记录', 'SESSION_INCOMPLETE');
        }
        $request = $this->request();
        $prep = $service->prepare($request);
        $state = $this->rebuildState($prep);
        $config = $request->config;

        $errors = DrawValidator::validate(
            $state, $request, $config, $prep['geo'], $prep['tiers'], $prep['byeIds']
        );
        if ($errors !== []) {
            throw new DrawException('会话签表校验失败：' . implode('；', $errors), 'VALIDATION_FAILED');
        }

        $phases = array_map(static fn (array $row) => $row['trace'], $this->data['drawn']);
        $optimization = null;
        if ($config->optimize) {
            $root = new XorShiftRng($this->seed());
            $optRng = $root->fork('session-optimize', 0);
            $report = SwapOptimizer::optimize(
                $state, $prep['geo'], $optRng, $config->optimizerPasses, $config->optimizerRestarts
            );
            $optimization = $report->toArray();

            $postErrors = DrawValidator::validate(
                $state, $request, $config, $prep['geo'], $prep['tiers'], $prep['byeIds']
            );
            if ($postErrors !== []) {
                throw new DrawException('会话优化后签表校验失败：' . implode('；', $postErrors), 'VALIDATION_FAILED');
            }
        }
        $cost = SeparationCost::vector($prep['geo'], $state->slotPlayer, $state->countryByPlayer);

        $outcome = [
            'state' => $state,
            'cost' => $cost,
            'phases' => $phases,
            'optimization' => $optimization,
            'depthAchieved' => $config->targetProtectionDepth,
            'ladder' => [],
        ];
        $record = $service->buildRecord($request, $this->seed(), $outcome, mode: 'staged');
        $this->data['finalRecordId'] = $record->id;
        if ($repository !== null) {
            $repository->save($record);
            $repository->saveSession($this->id(), $this->data);
        }
        return $record;
    }

    /**
     * 按已完成阶段重建 AssignmentState（每个 PHP 请求后从持久化数组恢复）。
     *
     * @param array<string,mixed> $prep
     */
    private function rebuildState(array $prep): AssignmentState
    {
        /** @var BracketGeometry $geo */
        $geo = $prep['geo'];
        $state = new AssignmentState($geo, $prep['players']);
        $state->byeRecipientIds = $prep['byeIds'];
        foreach ($this->data['drawn'] as $row) {
            StagePlacer::commit($state, StageResult::fromArray($row));
        }
        return $state;
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,mixed> $prep
     */
    private function drawItem(array $item, array $prep, AssignmentState $state, \TennisDraw\Random\Rng $stream): StageResult
    {
        $config = $prep['config'];
        $geo = $prep['geo'];
        return match ($item['kind']) {
            'fixed' => StagePlacer::placeFixedSeeds(
                array_values(array_filter($prep['tiers'], static fn ($t) => $t->fixed)),
                $prep['seedByRank'], $state, $prep['byeIds'], $geo, $stream->seedHex()
            ),
            'seed-tier' => StagePlacer::placeSeedTier(
                $prep['tiers'][array_search($item['tierId'], array_map(static fn ($t) => $t->id, $prep['tiers']), true)],
                $prep['seedByRank'], $state, $prep['byeIds'], $geo, $stream, $config
            ),
            'bye-field' => StagePlacer::placeByeField(
                $prep['ranked'], $prep['seedCount'], $prep['byeCount'],
                $state, $prep['byeIds'], $geo, $stream, $config, $config->targetProtectionDepth
            ),
            'role' => StagePlacer::placeRoleBatch(
                $item['role'], $prep['players'], $state, $geo, $stream, $config,
                $config->targetProtectionDepth
            ),
            default => throw new DrawException("未知会话阶段类型: {$item['kind']}", 'BAD_STAGE'),
        };
    }
}
