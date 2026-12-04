<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Human-readable text rendering of a DrawResult for the referee console / CLI.
 * The JSON API uses DrawResult::toArray() instead.
 */
final class BracketRenderer
{
    public static function render(DrawResult $r): string
    {
        $out = [];
        $line = str_repeat('=', 78);
        $thin = str_repeat('-', 78);

        $out[] = $line;
        $out[] = '  网球协会 · 赛事签表抽签结果 (Tennis Draw Service)';
        $out[] = "  赛事: {$r->tournamentName}";
        $out[] = "  Draw ID: {$r->drawId}   随机种子: {$r->masterSeed}   生成时间: {$r->generatedAt}";
        $out[] = "  签位: {$r->bracketSize}   种子数: {$r->config->resolvedSeedCount()}   策略: {$r->config->policy}";
        $out[] = $line;

        // ---- Seeds ----------------------------------------------------------
        $out[] = '';
        $out[] = '【种子安置】（#1 固定顶端位置 1，#2 固定底端位置 ' . $r->bracketSize . '，其余按档随机）';
        $out[] = sprintf('  %-4s %-22s %-5s %-8s %-6s %s', '排名', '选手', '国家', '排名分', '位置', '档区/方式');
        foreach ($r->seedPlacements as $s) {
            $rankTxt = $s['ranking'] ?? '-';
            $how = $s['draw'] === 'fixed' ? '固定端位' : '档内随机';
            $out[] = sprintf(
                '  #%-3d %-22s %-5s %-8s %-6d %s (%s)',
                $s['rank'],
                self::cut((string) $s['name'], 22),
                $s['country'],
                (string) $rankTxt,
                $s['slot'],
                $how,
                $s['group'],
            );
        }

        // ---- Byes -----------------------------------------------------------
        $out[] = '';
        $b = $r->byePlan;
        $out[] = '【轮空】共 ' . $b['count'] . ' 个轮空位，全部给予排名最高的选手：';
        $ranked = [];
        foreach ($b['recipientIds'] as $pid) {
            $p = $r->playersById[$pid] ?? null;
            if ($p) {
                $ranked[] = sprintf('%s(%s, Rk%s)', $p->name, $p->country, $p->ranking ?? '?');
            }
        }
        $out[] = '  ' . implode('、', $ranked);
        foreach ($b['anchors'] as $a) {
            $p = $r->playersById[$a['playerId']] ?? null;
            $out[] = "  · 非种子轮空锚点: {$p?->name} @ 位置 {$a['slot']}，搭档位 {$a['byeSlot']} = BYE";
        }

        // ---- Q / LL separate draws ------------------------------------------
        self::renderPool($out, '资格赛晋级者 (Q) 单独抽签', $r->qualifierDraw, $r->playersById);
        self::renderPool($out, '幸运落败者 (LL) 单独抽签', $r->luckyLoserDraw, $r->playersById);

        // ---- Round 1 --------------------------------------------------------
        $out[] = '';
        $out[] = $thin;
        $out[] = '【第一轮对阵 First Round】（⚠ = 同国相遇；BYE = 轮空）';
        $r1 = $r->rounds[0]['matches'] ?? [];
        $conflictSlots = [];
        foreach ($r->conflicts as $c) {
            if ($c['round'] === 1) {
                $conflictSlots[$c['slotA']] = true;
                $conflictSlots[$c['slotB']] = true;
            }
        }
        foreach ($r1 as $m) {
            $a = self::matchSide($m['playerA'] ?? null);
            $b = self::matchSide($m['playerB'] ?? null);
            $flag = isset($conflictSlots[$m['slotA']]) || isset($conflictSlots[$m['slotB']]) ? '  ⚠同国' : '';
            $out[] = sprintf(
                '  M%02d 位置%3d-%-3d  %-34s vs %-34s%s',
                $m['index'] + 1,
                $m['slotA'],
                $m['slotB'],
                self::pad($a, 34),
                self::pad($b, 34),
                $flag,
            );
        }

        // ---- Country conflict report ---------------------------------------
        $out[] = '';
        $out[] = $thin;
        $out[] = '【同国分离统计】（按最早可能相遇轮次计数，数值越小越好）';
        $parts = [];
        $maxRound = BracketTemplate::log2($r->bracketSize);
        for ($rr = 1; $rr <= $maxRound; $rr++) {
            $parts[] = 'R' . $rr . '=' . ($r->cost[$rr] ?? 0) . '(' . BracketTemplate::roundLabel($r->bracketSize, $rr) . ')';
        }
        $out[] = '  ' . implode('  ', $parts);
        $early = array_filter($r->conflicts, static fn (array $c): bool => $c['round'] <= 3);
        if ($early === []) {
            $out[] = '  前 3 轮无同国相遇。';
        } else {
            $out[] = '  前 3 轮同国相遇明细（最多显示 20 条）：';
            foreach (array_slice($early, 0, 20) as $c) {
                $out[] = sprintf(
                    "    R%d %-4s 位置 %3d-%-3d  %s vs %s",
                    $c['round'],
                    $c['country'],
                    $c['slotA'],
                    $c['slotB'],
                    $c['playerA']['name'],
                    $c['playerB']['name'],
                );
            }
            if (count($early) > 20) {
                $out[] = '    … 另有 ' . (count($early) - 20) . ' 条';
            }
        }

        // ---- Audit ----------------------------------------------------------
        $out[] = '';
        $out[] = $thin;
        $out[] = '【回溯重抽审计】';
        $out[] = "  共运行 {$r->audit['attemptsRun']} 次随机尝试，采用第 {$r->audit['chosenAttempt']} 次结果（按冲突向量最优）";
        foreach ($r->audit['attempts'] as $a) {
            $out[] = sprintf(
                '  #%-2d seed=%-10d hardR=%d %s nodes=%-6d backtracks=%-4d swaps=%-3d cost=%s %dms',
                $a['attempt'],
                $a['seed'],
                $a['hardRoundsEnforced'],
                $a['relaxedToSoft'] ? '已放松' : '严格',
                $a['searchNodes'],
                $a['backtracks'],
                $a['swapImprovements'],
                json_encode($a['cost'], JSON_UNESCAPED_UNICODE),
                $a['durationMs'],
            );
        }
        foreach ($r->warnings as $w) {
            $out[] = "  ⚠ 警告: {$w}";
        }

        $violations = DrawValidator::errors($r);
        $out[] = '';
        $out[] = $violations === []
            ? '  规则校验: PASS（种子档区 / 轮空 / Q·LL 池 / 全员唯一入表 全部通过）'
            : '  规则校验: FAIL';
        foreach ($violations as $v) {
            $out[] = "    ✗ {$v}";
        }
        $out[] = $line;

        return implode("\n", $out) . "\n";
    }

    private static function renderPool(array &$out, string $title, array $draw, array $byId): void
    {
        $assign = $draw['assignments'] ?? [];
        if ($assign === []) {
            return;
        }
        $out[] = '';
        $out[] = "【{$title}】（独立随机抽签，池位 " . implode(',', $draw['poolSlots']) . '）';
        $rows = [];
        foreach ($assign as $slot => $pid) {
            $p = $byId[$pid] ?? null;
            $rows[] = sprintf('  位置 %-3d <- %s (%s%s)', $slot, $p?->name ?? $pid, $p?->country ?? '?', $p?->ranking ? ", Rk{$p->ranking}" : '');
        }
        $out[] = implode("\n", $rows);
    }

    /** @param array<string,mixed>|null $side */
    private static function matchSide(?array $side): string
    {
        if ($side === null) {
            return '?';
        }
        if (!empty($side['bye'])) {
            return '轮空 BYE';
        }
        $rk = isset($side['ranking']) && $side['ranking'] !== null ? "[{$side['ranking']}]" : '';
        return ($side['name'] ?? '?') . '(' . ($side['country'] ?? '?') . ')' . $rk;
    }

    private static function cut(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    /** Pad to visible width treating ASCII as 1; good enough for latin player names. */
    private static function pad(string $s, int $width): string
    {
        $len = strlen($s); // names here are ASCII-ish; country codes ASCII
        return $len >= $width ? $s : $s . str_repeat(' ', $width - $len);
    }
}
