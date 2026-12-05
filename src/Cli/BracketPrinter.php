<?php

declare(strict_types=1);

namespace TennisDraw\Cli;

use TennisDraw\Draw\DrawRecord;
use TennisDraw\Draw\SeparationCost;

/**
 * 把抽签记录渲染成终端可读的签表/报告文本（CLI demo 用）。
 */
final class BracketPrinter
{
    public static function render(DrawRecord $r): string
    {
        $lines = [];
        $cfg = $r->config;
        $size = (int) ($cfg['drawSize'] ?? 0);
        $rounds = (int) log($size, 2);

        $lines[] = str_repeat('=', 78);
        $lines[] = "  {$r->eventName} · 签表抽签结果";
        $lines[] = str_repeat('=', 78);
        $lines[] = '记录 ID   : ' . $r->id . ($r->redrawOf ? "（重抽自 {$r->redrawOf}）" : '');
        $lines[] = '主种子    : ' . $r->seed . '（CSPRNG 生成，可 replay 复现）';
        $lines[] = "签位规模  : {$size}（{$rounds} 轮）  种子数: " . ($cfg['seedCount'] ?? '默认')
            . "  保护深度目标/达成: {$r->policy['protectionDepthTarget']}/{$r->policy['protectionDepthAchieved']}";
        $lines[] = '生成时间  : ' . $r->createdAt;
        $lines[] = '校验和    : ' . $r->checksum;
        $lines[] = '';

        // 首轮对阵（按印刷位置成对）
        $bySlot = [];
        foreach ($r->assignment as $row) {
            $bySlot[$row['slot']] = $row;
        }
        $lines[] = '【第一轮对阵 · 按签表位置】';
        $lines[] = str_repeat('-', 78);
        for ($j = 0; $j < $size / 2; $j++) {
            $a = 2 * $j;
            $b = $a + 1;
            $lines[] = sprintf('M%02d  %s  ⚔  %s', $j + 1, self::side($bySlot[$a] ?? null), self::side($bySlot[$b] ?? null));
        }
        $lines[] = '';

        // 轮空清单
        if ($r->byes !== []) {
            $lines[] = '【轮空分配（只给排名最高者）】';
            foreach ($r->byes as $bye) {
                $seed = $bye['seedRank'] !== null ? "（{$bye['seedRank']}号种子）" : '';
                $lines[] = sprintf(
                    "  位置 %2d 为轮空 → 位置 %2d 的 %s [%s, 排名%s]%s 自动晋级",
                    $bye['byePosition'], $bye['recipientPosition'],
                    $bye['playerName'], $bye['country'],
                    $bye['ranking'] ?? '—', $seed
                );
            }
            $lines[] = '';
        }

        // 同国分离报告
        $lines[] = '【同国相遇代价向量 c(轮次)=同国选手最早相遇在该轮的对数】';
        $cost = $r->cost;
        $parts = [];
        for ($h = 1; $h <= $rounds; $h++) {
            $label = self::roundName($size, $h);
            $count = $cost[$h] ?? 0;
            $parts[] = $label . ':' . $count;
        }
        $lines[] = '  ' . implode('  ', $parts);
        $early1 = SeparationCost::earlyCollisions($cost, 1);
        $early2 = SeparationCost::earlyCollisions($cost, 2);
        $lines[] = "  → 首轮同国对阵: {$early1} 场；前两轮累计同国相遇: {$early2} 对；标量分: "
            . SeparationCost::score($cost);
        $lines[] = '';

        // 保护阶梯
        $lines[] = '【回溯/放宽阶梯】';
        foreach ($r->ladder as $step) {
            $mark = ($step['status'] ?? '') === 'success' ? '✓ 成功' : '✗ 失败';
            $lines[] = "  D={$step['depth']} {$mark}" . (isset($step['reason']) ? " — {$step['reason']}" : '');
        }
        $lines[] = '';

        // 优化
        if ($r->optimization !== null) {
            $o = $r->optimization;
            $lines[] = '【同国交换优化】接受交换 ' . $o['acceptedSwaps'] . ' 次，随机扰动 '
                . $o['randomKicks'] . ' 次，重启 ' . $o['restarts'] . ' 轮；标量分 '
                . $o['scoreBefore'] . ' → ' . $o['scoreAfter'];
            $lines[] = '';
        }

        // 阶段审计
        $lines[] = '【抽签阶段审计（RNG 子流种子）】';
        foreach ($r->phases as $p) {
            $lines[] = sprintf('  - %-28s [%s] stream=%s 搜索节点=%d', $p['title'] ?? $p['phase'], $p['kind'], $p['rngStreamSeed'], $p['searchNodes'] ?? 0);
        }
        $lines[] = '';
        $lines[] = str_repeat('=', 78);

        return implode("\n", $lines);
    }

    private static function side(?array $row): string
    {
        if ($row === null) {
            return self::pad('(空缺)', 26) . ' 位置?';
        }
        if (!empty($row['bye'])) {
            $who = $row['byeRecipientName'] ?? '?';
            return self::pad("轮空 BYE（对手:{$who}）", 30) . sprintf('位置%2d', $row['position']);
        }
        $seed = $row['seedRank'] !== null ? "#{$row['seedRank']} " : '';
        $roleTag = match ($row['role'] ?? '') {
            'qualifier' => ' [Q]',
            'lucky_loser' => ' [LL]',
            default => '',
        };
        $text = sprintf('%s%s [%s 排名%s]%s', $seed, $row['name'], $row['country'], $row['ranking'] ?? '—', $roleTag);
        return self::pad($text, 34) . sprintf('位置%2d', $row['position']);
    }

    private static function pad(string $s, int $width): string
    {
        $w = mb_strwidth($s);
        if ($w >= $width) {
            return $s . ' ';
        }
        return $s . str_repeat(' ', $width - $w);
    }

    private static function roundName(int $size, int $h): string
    {
        $k = (int) log($size, 2);
        return match ($h) {
            $k => '决赛',
            $k - 1 => '半决赛',
            $k - 2 => '1/4决',
            $k - 3 => '1/8决',
            $k - 4 => '1/16决',
            default => "R{$h}",
        };
    }
}
