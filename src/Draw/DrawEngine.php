<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Orchestrates the complete draw service.
 *
 * One draw() call runs several independent *attempts*. Each attempt has its own
 * deterministic RNG stream and performs the ceremony in the official order:
 *
 *   1. Seed draw   : #1/#2 fixed at the two ends; every tier (3-4, 5-8, ...)
 *                    is uniformly shuffled into its designated section slots.
 *   2. Byes        : B = N - P empty slots become BYE markers; the B highest
 *                    ranked entrants receive them. Seeded recipients keep their
 *                    template slot (BYE on the R1 partner); other recipients get
 *                    randomly oriented, geographically free bye matches.
 *   3. Q / LL draw : qualifier and lucky-loser players are separately shuffled
 *                    into spread reserved pools.
 *   4. Direct draw : the remaining positions are filled by the randomized
 *                    backtracking solver, minimising the lexicographic
 *                    same-country conflict vector (strict-r1 tries a hard
 *                    first-round separation first and relaxes if impossible).
 *   5. Swap polish  : constraint-safe hill climbing on movable pools.
 *
 * Attempts are compared by final conflict vector; the best is returned with a
 * full audit trail (master seed, per-attempt seeds, search stats, relaxation).
 * Re-running with the same master seed reproduces the identical result.
 */
final class DrawEngine
{
    /**
     * @param array<int, Player|array<string,mixed>> $playerInput
     */
    public function draw(array $playerInput, DrawConfig $config = new DrawConfig()): DrawResult
    {
        $players = $this->normalizePlayers($playerInput);
        $byId = [];
        foreach ($players as $p) {
            $byId[$p->id] = $p;
        }

        $n = $config->bracketSize;
        if (!BracketTemplate::isPowerOfTwo($n)) {
            throw new DrawException("签位 bracketSize 必须是 2 的幂（如 32/64/128），收到 {$n}");
        }
        $sCount = $config->resolvedSeedCount();
        if ($sCount < 2 || $sCount > $n) {
            throw new DrawException("种子数 seedCount={$sCount} 非法（需 2..{$n} 且为 2 的幂）");
        }
        if ($config->maxAttempts < 1) {
            throw new DrawException('maxAttempts 至少为 1');
        }

        // --- Seeds: referee list (by rank order) or automatic top-S direct --
        $seedPlayers = $this->resolveSeeds($config, $players, $byId, $sCount);
        $seedRankOf = [];
        foreach ($seedPlayers as $i => $p) {
            $seedRankOf[$p->id] = $i + 1;
        }

        $pCount = count($players);
        if ($pCount > $n) {
            throw new DrawException("参赛人数 {$pCount} 超过签位 {$n}，请增大签位");
        }
        $byeCount = $n - $pCount;
        if ($byeCount > $pCount) {
            throw new DrawException(
                "轮空数 {$byeCount} 超过参赛人数 {$pCount}：签位 {$n} 相对报名人数过大，请改用更小的 2 次幂签位",
            );
        }

        // Bye recipients = the B highest-ranked entrants overall ("轮空只给排名最高的人").
        $rankedAll = $players;
        usort($rankedAll, [Player::class, 'compareRanking']);
        $byeRecipients = array_slice($rankedAll, 0, $byeCount);
        $recipientIds = array_map(static fn (Player $p): string => $p->id, $byeRecipients);
        $recipientSet = array_flip($recipientIds);

        $template = BracketTemplate::template($n, $sCount);
        $templateGroups = [];
        for ($r = 1; $r <= $sCount; $r++) {
            $templateGroups[] = ['rank' => $r, 'slots' => $template[$r]];
        }

        $masterSeed = $config->masterSeed ?? random_int(1, 0x7fffffff);
        $masterRng = new Rng($masterSeed);

        $attemptsAudit = [];
        $best = null;
        $chosenAttempt = 0;
        $target = $config->targetEarlyRounds;

        for ($attempt = 1; $attempt <= $config->maxAttempts; $attempt++) {
            $attemptSeed = $masterRng->deriveSeed();
            $rng = new Rng($attemptSeed);
            $out = $this->runAttempt(
                $config,
                $rng,
                $attempt,
                $n,
                $sCount,
                $players,
                $byId,
                $seedPlayers,
                $seedRankOf,
                $template,
                $byeRecipients,
                $recipientIds,
                $recipientSet,
            );
            $attemptsAudit[] = $out['audit'];

            if ($best === null || CostVector::compare($out['cost'], $best['cost']) < 0) {
                $best = $out;
                $chosenAttempt = $attempt;
            }
            if ($target !== null && $target > 0 && CostVector::meetsEarlyTarget($best['cost'], $target)) {
                break;
            }
        }

        assert($best !== null);

        $conflicts = $this->buildConflictList($best['slotPlayer'], $byId, $n);
        $rounds = BracketBuilder::build($n, $best['slotPlayer'], $byId);

        $warnings = $best['warnings'];
        if ($target !== null && $target > 0 && !CostVector::meetsEarlyTarget($best['cost'], $target)) {
            $warnings[] = "经过 {$chosenAttempt} 次随机回溯重抽，前 {$target} 轮仍存在同国相遇（已取最优）";
        }

        $drawId = 'DRAW-' . strtoupper(substr(
            hash('sha256', $masterSeed . '|' . implode(',', array_map(static fn (Player $p) => $p->id, $players)) . '|' . $sCount),
            0,
            12,
        ));

        $result = new DrawResult(
            drawId: $drawId,
            masterSeed: $masterSeed,
            tournamentName: $config->tournamentName,
            generatedAt: date('c'),
            config: $config,
            bracketSize: $n,
            players: $players,
            playersById: $byId,
            slotPlayer: $best['slotPlayer'],
            seedPlacements: $best['seedPlacements'],
            byePlan: $best['byePlan'],
            qualifierDraw: $best['qualifierDraw'],
            luckyLoserDraw: $best['luckyLoserDraw'],
            rounds: $rounds,
            cost: $best['cost'],
            conflicts: $conflicts,
            audit: [
                'masterSeed' => $masterSeed,
                'attemptsRun' => count($attemptsAudit),
                'chosenAttempt' => $chosenAttempt,
                'attempts' => $attemptsAudit,
                'rules' => [
                    'seed1_fixed' => 'position 1',
                    'seed2_fixed' => "position {$n}",
                    'seed3_4' => 'random within tier slots {N/2, N/2+1}',
                    'tiers' => 'seeds 5-8, 9-16, ... shuffled into doubling section slot sets',
                    'byes' => "B={$byeCount} awarded to top-B ranked entrants",
                    'qualifier_lucky_loser' => 'separate random pools',
                    'country_policy' => $config->policy === DrawConfig::POLICY_STRICT_R1
                        ? 'hard no-same-country R1 when feasible, then lexicographic minimization'
                        : 'lexicographic minimization of same-country pairs by earliest round',
                ],
            ],
            warnings: $warnings,
            templateGroups: $templateGroups,
            slotClass: $best['slotClass'],
        );

        $violations = DrawValidator::errors($result);
        if ($violations !== []) {
            throw new DrawException('抽签结果未通过规则校验', $violations);
        }

        return $result;
    }

    /**
     * Normalise raw input (arrays or Player objects) and collect all id errors.
     *
     * @param array<int, Player|array<string,mixed>> $input
     * @return Player[]
     */
    private function normalizePlayers(array $input): array
    {
        if ($input === []) {
            throw new DrawException('报名选手列表为空');
        }
        $players = [];
        $seenIds = [];
        $errors = [];
        foreach ($input as $row) {
            $p = $row instanceof Player ? $row : Player::fromArray($row);
            if ($p->id === '') {
                $errors[] = '存在缺少 id 的选手';
                continue;
            }
            if ($p->country === '') {
                $errors[] = "选手 {$p->id} 缺少 country";
            }
            if (isset($seenIds[$p->id])) {
                $errors[] = "选手 id 重复: {$p->id}";
                continue;
            }
            $seenIds[$p->id] = true;
            $players[] = $p;
        }
        if ($errors !== []) {
            throw new DrawException('报名数据校验失败', array_values(array_unique($errors)));
        }
        return $players;
    }

    /**
     * @param Player[] $players
     * @param array<string,Player> $byId
     * @return Player[] seed players in rank order (rank 1 first)
     */
    private function resolveSeeds(DrawConfig $config, array $players, array $byId, int $sCount): array
    {
        if ($config->seedPlayerIds !== null) {
            $ids = $config->seedPlayerIds;
            if (count($ids) !== $sCount) {
                throw new DrawException("裁判指定种子名单数量 " . count($ids) . " 与 seedCount={$sCount} 不一致");
            }
            $seeds = [];
            foreach ($ids as $i => $id) {
                if (!isset($byId[$id])) {
                    throw new DrawException("指定种子 #" . ($i + 1) . " 的玩家 id 不存在: {$id}");
                }
                $seeds[] = $byId[$id];
            }
            return $seeds;
        }

        $direct = array_values(array_filter($players, static fn (Player $p): bool => $p->entryType === Player::DIRECT));
        usort($direct, [Player::class, 'compareRanking']);
        if (count($direct) < $sCount) {
            throw new DrawException(
                "直接报名选手 " . count($direct) . " 人，不足以排出 {$sCount} 名种子（种子按排名从直接报名选手中产生）",
            );
        }
        return array_slice($direct, 0, $sCount);
    }

    /**
     * One complete randomized draw attempt.
     *
     * @param Player[] $players
     * @param array<string,Player> $byId
     * @param Player[] $seedPlayers rank order
     * @param array<string,int> $seedRankOf
     * @param array<int,int[]> $template
     * @param Player[] $byeRecipients
     * @param string[] $recipientIds
     * @param array<string,true> $recipientSet
     * @return array<string,mixed>
     */
    private function runAttempt(
        DrawConfig $config,
        Rng $rng,
        int $attemptNumber,
        int $n,
        int $sCount,
        array $players,
        array $byId,
        array $seedPlayers,
        array $seedRankOf,
        array $template,
        array $byeRecipients,
        array $recipientIds,
        array $recipientSet,
    ): array {
        $started = microtime(true);
        $sp = array_fill(1, $n, null);
        $slotClass = [];
        $seedPlacements = [];
        $seedSlotOfRank = [];
        $warnings = [];

        // ---- Stage 1: seed tier draw ----------------------------------------
        // #1 and #2 are fixed at the two ends.
        $this->placeFixedSeed($sp, $slotClass, $seedPlacements, $seedSlotOfRank, 1, $seedPlayers[0], 1);
        $this->placeFixedSeed($sp, $slotClass, $seedPlacements, $seedSlotOfRank, 2, $seedPlayers[1], $n);

        // Tiers m = 2,4,...,S/2 : the canonical tier seeds (ranks m+1..2m,
        // i.e. seedPlayers indices m..2m-1) are assigned by a uniform random
        // bijection onto the tier's designated section slots. Shuffling the
        // slots and zipping the rank-ordered tier players keeps rank <-> slot
        // lookup consistent for the bye stage.
        for ($m = 2; $m <= intdiv($sCount, 2); $m *= 2) {
            $tierPlayers = array_slice($seedPlayers, $m, $m);
            if (count($tierPlayers) !== $m) {
                throw new DrawException("种子档 m={$m} 选手数量不足");
            }
            $slots = $rng->shuffle(BracketTemplate::tierSlots($n, $m));
            if (count($slots) !== $m) {
                throw new DrawException("种子档 m={$m} 槽位数量异常");
            }
            foreach ($slots as $i => $slot) {
                $rank = $m + 1 + $i;
                $p = $tierPlayers[$i];
                if ($sp[$slot] !== null) {
                    throw new DrawException("种子槽位 {$slot} 在档区间重叠");
                }
                $sp[$slot] = $p->id;
                $slotClass[$slot] = 'seed';
                $seedSlotOfRank[$rank] = $slot;
                $seedPlacements[] = [
                    'rank' => $rank,
                    'playerId' => $p->id,
                    'name' => $p->name,
                    'country' => $p->country,
                    'ranking' => $p->ranking,
                    'slot' => $slot,
                    'group' => "tier-{$m}",
                    'draw' => 'random',
                ];
            }
        }
        // Seed placements are emitted rank order for readability.
        usort($seedPlacements, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        // ---- Stage 2a: BYE markers beside seeded bye recipients -------------
        $markers = []; // markerSlot => recipientId
        foreach ($seedPlayers as $i => $p) {
            $rank = $i + 1;
            if (!isset($recipientSet[$p->id])) {
                continue;
            }
            $seedSlot = $seedSlotOfRank[$rank] ?? ($rank === 1 ? 1 : $n);
            $partner = BracketTemplate::partner($seedSlot);
            if ($sp[$partner] !== null) {
                throw new DrawException("轮空搭档位 {$partner} 已被占用");
            }
            $sp[$partner] = SolverState::BYE;
            $slotClass[$partner] = 'bye';
            $markers[$partner] = $p->id;
        }

        // ---- Stage 2b: non-seed bye recipients get free bye matches ---------
        $extraRecipients = array_values(array_filter(
            $byeRecipients,
            static fn (Player $p): bool => !isset($seedRankOf[$p->id]),
        ));
        $eligibleMatches = [];
        for ($match = 0; $match < intdiv($n, 2); $match++) {
            $a = 2 * $match + 1;
            $b = $a + 1;
            if ($sp[$a] === null && $sp[$b] === null) {
                $eligibleMatches[] = [$a, $b];
            }
        }
        $eligibleMatches = $rng->shuffle($eligibleMatches);
        if (count($eligibleMatches) < count($extraRecipients)) {
            throw new DrawException('没有足够的空首轮比赛安置非种子轮空获得者');
        }
        $anchors = [];
        $shuffledExtra = $rng->shuffle($extraRecipients);
        foreach ($shuffledExtra as $i => $p) {
            [$a, $b] = $eligibleMatches[$i];
            if ($rng->nextInt(2) === 0) {
                $anchor = $a;
                $byeSlot = $b;
            } else {
                $anchor = $b;
                $byeSlot = $a;
            }
            $sp[$anchor] = $p->id;
            $sp[$byeSlot] = SolverState::BYE;
            $slotClass[$anchor] = 'bye-anchor';
            $slotClass[$byeSlot] = 'bye';
            $anchors[] = ['playerId' => $p->id, 'slot' => $anchor, 'byeSlot' => $byeSlot];
        }

        $byePlan = [
            'count' => count($recipientIds),
            'recipientIds' => $recipientIds,
            'markers' => $markers,
            'anchors' => $anchors,
        ];

        // ---- Stage 3: separate qualifier / lucky-loser draws ----------------
        $qualifierDraw = $this->separatePoolDraw(
            $config, $rng, $sp, $slotClass, $players, $recipientSet, Player::QUALIFIER, SwapImprover::CLASS_QUALIFIER,
        );
        $luckyDraw = $this->separatePoolDraw(
            $config, $rng, $sp, $slotClass, $players, $recipientSet, Player::LUCKY_LOSER, SwapImprover::CLASS_LUCKY,
        );

        // ---- Stage 4: backtracking country-aware direct draw ----------------
        $remainingDirect = array_values(array_filter(
            $players,
            static fn (Player $p): bool => $p->entryType === Player::DIRECT
                && !isset($seedRankOf[$p->id])
                && !isset($recipientSet[$p->id]),
        ));
        $nullSlots = 0;
        for ($s = 1; $s <= $n; $s++) {
            if ($sp[$s] === null) {
                $nullSlots++;
            }
        }
        if ($nullSlots !== count($remainingDirect)) {
            throw new DrawException(
                "槽位核算失败：剩余空槽 {$nullSlots}，待抽直接选手 " . count($remainingDirect),
            );
        }

        $solver = new BacktrackingSolver($rng, $config->nodeBudget, $config->maxSolutionsPerAttempt);
        $levels = $config->policy === DrawConfig::POLICY_STRICT_R1 ? [1, 0] : [0];
        $outcome = null;
        $hardUsed = 0;
        $relaxed = false;
        $levelAudit = [];
        foreach ($levels as $hard) {
            $state = new SolverState($n, $sp, $byId);
            $oc = $solver->solve($state, array_map(static fn (Player $p) => $p->id, $remainingDirect), $byId, $hard);
            $levelAudit[] = [
                'hardRounds' => $hard,
                'complete' => $oc->complete,
                'nodes' => $oc->nodes,
                'backtracks' => $oc->backtracks,
                'solutions' => $oc->solutions,
                'budgetExceeded' => $oc->budgetExceeded,
            ];
            if ($oc->complete) {
                $outcome = $oc;
                $hardUsed = $hard;
                break;
            }
            if ($hard === 1) {
                $relaxed = true;
                $warnings[] = '严格“首轮无同国”在本次随机搜索中不可行或预算耗尽，已回溯放松为全局最优约束并重抽';
            }
        }
        if ($outcome === null) {
            throw new DrawException('回溯求解器未能给出完整抽签（不应发生：软约束始终可完成）');
        }

        $sp = $outcome->assignment;
        for ($s = 1; $s <= $n; $s++) {
            if (!isset($slotClass[$s]) && is_string($sp[$s] ?? null) && $sp[$s] !== SolverState::BYE) {
                $slotClass[$s] = SwapImprover::CLASS_DIRECT;
            }
        }
        $cost = $outcome->cost;

        // ---- Stage 5: swap polish -------------------------------------------
        $improved = SwapImprover::improve($sp, $byId, $n, $slotClass, $cost, $rng, $config->swapMax);
        $sp = $improved['assignment'];
        $cost = CostVector::bucketsForAssignment($sp, $byId, $n);

        // Swap polish may have permuted Q/LL players inside their own pools;
        // refresh the separate-draw records so they mirror the final slots.
        $qualifierDraw = $this->syncPoolAssignments($qualifierDraw, $sp);
        $luckyDraw = $this->syncPoolAssignments($luckyDraw, $sp);

        $audit = [
            'attempt' => $attemptNumber,
            'seed' => $rng->seed(),
            'policy' => $config->policy,
            'hardRoundsEnforced' => $hardUsed,
            'relaxedToSoft' => $relaxed,
            'searchNodes' => $outcome->nodes,
            'backtracks' => $outcome->backtracks,
            'solutionsFound' => $outcome->solutions,
            'budgetExceeded' => $outcome->budgetExceeded,
            'swapImprovements' => $improved['swaps'],
            'cost' => $cost,
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
            'searchLevels' => $levelAudit,
        ];
        if ($outcome->budgetExceeded) {
            $warnings[] = '本次回溯搜索触及节点预算，采用了已找到的最优解（可提高 nodeBudget 或 maxAttempts）';
        }

        return [
            'slotPlayer' => $sp,
            'cost' => $cost,
            'slotClass' => $slotClass,
            'seedPlacements' => $seedPlacements,
            'byePlan' => $byePlan,
            'qualifierDraw' => $qualifierDraw,
            'luckyLoserDraw' => $luckyDraw,
            'audit' => $audit,
            'warnings' => $warnings,
        ];
    }

    private function placeFixedSeed(
        array &$sp,
        array &$slotClass,
        array &$seedPlacements,
        array &$seedSlotOfRank,
        int $rank,
        Player $player,
        int $slot,
    ): void {
        if ($sp[$slot] !== null) {
            throw new DrawException("固定种子位置 {$slot} 冲突");
        }
        $sp[$slot] = $player->id;
        $slotClass[$slot] = 'seed';
        $seedSlotOfRank[$rank] = $slot;
        $seedPlacements[] = [
            'rank' => $rank,
            'playerId' => $player->id,
            'name' => $player->name,
            'country' => $player->country,
            'ranking' => $player->ranking,
            'slot' => $slot,
            'group' => $rank === 1 ? 'fixed-top' : 'fixed-bottom',
            'draw' => 'fixed',
        ];
    }

    /**
     * Rebuild a pool draw's slot=>player records from the final assignment
     * (pool slot set is immutable; only the permutation inside may change).
     *
     * @param array{poolSlots:int[],assignments:array<int,string>} $draw
     * @param array<int,string|null> $sp
     * @return array{poolSlots:int[],assignments:array<int,string>}
     */
    private function syncPoolAssignments(array $draw, array $sp): array
    {
        $assignments = [];
        foreach ($draw['poolSlots'] as $slot) {
            $occ = $sp[$slot] ?? null;
            if (is_string($occ) && $occ !== SolverState::BYE) {
                $assignments[$slot] = $occ;
            }
        }
        $draw['assignments'] = $assignments;
        return $draw;
    }

    /**
     * Separate random draw for one entry class (qualifier / lucky loser) into a
     * geographically spread reserved pool of currently free slots.
     *
     * @param Player[] $players
     * @param array<string,true> $recipientSet
     * @return array{poolSlots:int[],assignments:array<int,string>}
     */
    private function separatePoolDraw(
        DrawConfig $config,
        Rng $rng,
        array &$sp,
        array &$slotClass,
        array $players,
        array $recipientSet,
        string $type,
        string $class,
    ): array {
        $members = array_values(array_filter(
            $players,
            static fn (Player $p): bool => $p->entryType === $type && !isset($recipientSet[$p->id]),
        ));
        $free = [];
        for ($s = 1; $s <= count($sp); $s++) {
            if ($sp[$s] === null) {
                $free[] = $s;
            }
        }
        $pool = BracketTemplate::spreadPick($free, count($members), $rng);
        $drawn = $rng->shuffle($members);
        $assignments = [];
        foreach ($pool as $i => $slot) {
            $p = $drawn[$i];
            $sp[$slot] = $p->id;
            $slotClass[$slot] = $class;
            $assignments[$slot] = $p->id;
        }
        return ['poolSlots' => $pool, 'assignments' => $assignments];
    }

    /**
     * @param array<int,string|null> $sp
     * @param array<string,Player> $byId
     * @return array<int,array<string,mixed>>
     */
    private function buildConflictList(array $sp, array $byId, int $n): array
    {
        $list = [];
        for ($a = 1; $a <= $n; $a++) {
            $pa = $sp[$a] ?? null;
            if (!is_string($pa) || $pa === SolverState::BYE || !isset($byId[$pa])) {
                continue;
            }
            for ($b = $a + 1; $b <= $n; $b++) {
                $pb = $sp[$b] ?? null;
                if (!is_string($pb) || $pb === SolverState::BYE || !isset($byId[$pb])) {
                    continue;
                }
                $ua = $byId[$pa];
                $ub = $byId[$pb];
                if ($ua->country !== $ub->country) {
                    continue;
                }
                $r = BracketTemplate::lcaRound($a, $b);
                $list[] = [
                    'round' => $r,
                    'roundLabel' => BracketTemplate::roundLabel($n, $r),
                    'country' => $ua->country,
                    'slotA' => $a,
                    'slotB' => $b,
                    'playerA' => ['id' => $ua->id, 'name' => $ua->name],
                    'playerB' => ['id' => $ub->id, 'name' => $ub->name],
                ];
            }
        }
        usort($list, static fn (array $x, array $y): int => [$x['round'], $x['slotA'], $x['slotB']] <=> [$y['round'], $y['slotA'], $y['slotB']]);
        return $list;
    }
}
