<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Random\Rng;

/**
 * 同国分离的事后优化器。
 *
 * 构造阶段的 CSP 已保证最高可行保护深度（默认首轮不同国）。本优化器在不破坏任何
 * 硬规则的前提下继续压低字典序代价向量：只在 {@see AssignmentState::swapKey()}
 * 划定的等价类内部交换两名选手——
 *   - 同一种子档且轮空角色相同的两个种子；
 *   - 轮空批次（非种子的前 B 名）内部；
 *   - 同一身份批次（直接/资格赛/幸运落败）内部。
 * 因此种子档位集合、轮空配对、批次分抽语义都保持不变。
 *
 * 采用“随机配对扫描 + 严格字典序改善才接受”的首改进爬山，并做若干次随机扰动重启；
 * 所有随机动作来自记录的 RNG 子流，结果可复现。
 */
final class SwapOptimizer
{
    /**
     * @return OptimizeReport
     */
    public static function optimize(
        AssignmentState $state,
        BracketGeometry $geo,
        Rng $rng,
        int $maxPasses = 24,
        int $restarts = 6,
    ): OptimizeReport {
        $costBefore = SeparationCost::vector($geo, $state->slotPlayer, $state->countryByPlayer);
        $cost = $costBefore;
        $globalBest = $cost;
        $bestSnapshot = $state->snapshot();

        $acceptedSwaps = 0;
        $kickCount = 0;
        $swapLog = [];
        $logLimit = 300;

        $classGroups = static function () use ($state): array {
            $groups = [];
            foreach (array_keys($state->slotPlayer) as $slot) {
                $key = $state->swapKey($slot);
                $groups[$key][] = $slot;
            }
            return $groups;
        };

        $descend = static function (int $passBudget) use (
            $state, $geo, $rng, &$cost, &$acceptedSwaps, &$swapLog, $logLimit, $classGroups
        ): int {
            $moves = 0;
            for ($pass = 0; $pass < $passBudget; $pass++) {
                $improvedThisPass = false;
                $groups = $classGroups();
                $pairs = [];
                foreach ($groups as $slots) {
                    $n = count($slots);
                    for ($i = 0; $i < $n; $i++) {
                        for ($j = $i + 1; $j < $n; $j++) {
                            $pairs[] = [$slots[$i], $slots[$j]];
                        }
                    }
                }
                $pairs = $rng->shuffle($pairs);
                foreach ($pairs as [$sa, $sb]) {
                    $delta = SeparationCost::swapDelta(
                        $geo, $state->slotPlayer, $state->countryByPlayer, $sa, $sb
                    );
                    $candidate = SeparationCost::applyDelta($cost, $delta);
                    if (SeparationCost::compare($candidate, $cost) < 0) {
                        $pidA = $state->slotPlayer[$sa];
                        $pidB = $state->slotPlayer[$sb];
                        $state->swapPlayers($sa, $sb);
                        $cost = $candidate;
                        $acceptedSwaps++;
                        $moves++;
                        $improvedThisPass = true;
                        if (count($swapLog) < $logLimit) {
                            $swapLog[] = [
                                'slotA' => $sa, 'positionA' => $sa + 1, 'playerA' => $pidA,
                                'slotB' => $sb, 'positionB' => $sb + 1, 'playerB' => $pidB,
                                'roundDelta' => array_values($delta),
                            ];
                        }
                    }
                }
                if (!$improvedThisPass) {
                    break; // 局部最优
                }
            }
            return $moves;
        };

        // 第 0 轮：直接对构造结果下降
        $descend($maxPasses);
        if (SeparationCost::compare($cost, $globalBest) < 0) {
            $globalBest = $cost;
            $bestSnapshot = $state->snapshot();
        }

        // 随机扰动 + 再下降，保留全局最优
        for ($r = 1; $r <= $restarts; $r++) {
            $state->restore($bestSnapshot);
            $cost = $globalBest;

            $groups = $classGroups();
            $nonEmpty = array_values(array_filter($groups, static fn ($g) => count($g) >= 2));
            if ($nonEmpty === []) {
                break;
            }
            $kicks = 6 + $rng->nextInt(14); // 6..19 次随机合法交换
            for ($k = 0; $k < $kicks; $k++) {
                $group = $nonEmpty[$rng->nextInt(count($nonEmpty))];
                $i = $rng->nextInt(count($group));
                $j = $rng->nextInt(count($group));
                if ($i === $j) {
                    continue;
                }
                $state->swapPlayers($group[$i], $group[$j]);
                $kickCount++;
            }

            $descend($maxPasses);
            if (SeparationCost::compare($cost, $globalBest) < 0) {
                $globalBest = $cost;
                $bestSnapshot = $state->snapshot();
            }
        }

        $state->restore($bestSnapshot);
        $costAfter = SeparationCost::vector($geo, $state->slotPlayer, $state->countryByPlayer);

        return new OptimizeReport(
            costBefore: $costBefore,
            costAfter: $costAfter,
            acceptedSwaps: $acceptedSwaps,
            kicks: $kickCount,
            restarts: $restarts,
            swapLog: $swapLog,
        );
    }
}
