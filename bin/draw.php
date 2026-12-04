<?php

declare(strict_types=1);

/**
 * Tennis draw service — CLI entry point / demo.
 *
 *   php bin/draw.php                      # built-in synthetic 64-draw demo
 *   php bin/draw.php --json               # same, machine-readable JSON
 *   php bin/draw.php --seed=7             # pin the master seed (reproducible)
 *   php bin/draw.php --policy=optimize     # soft optimisation only (no strict R1)
 *   php bin/draw.php --attempts=32
 *   php bin/draw.php --file=examples/draw-request.json   # custom JSON payload
 *
 * Exit code 0 on a valid draw, 1 on validation / input error.
 */

require __DIR__ . '/../src/autoload.php';

use TennisDraw\Draw\DrawConfig;
use TennisDraw\Draw\DrawEngine;
use TennisDraw\Draw\DrawException;
use TennisDraw\Draw\BracketRenderer;

$options = getopt('', ['file::', 'seed::', 'policy::', 'attempts::', 'json', 'help']);

if (isset($options['help'])) {
    echo <<<TXT
网球赛事抽签服务 CLI
  --file=<path>     从 JSON 文件读取 {tournament,config,players} 请求
  --seed=<int>      主随机种子（相同输入+种子可复现）
  --policy=<name>   strict-r1（默认，首轮同国硬约束+放松）| optimize（纯优化）
  --attempts=<n>    随机回溯重抽尝试次数（默认 12）
  --json            输出 JSON 而非文本签表
  --help            显示本帮助

TXT;
    exit(0);
}

/** Build the built-in demo field: 64 slots, 16 seeds, 48 direct + 8 Q + 2 LL = 58 -> 6 byes. */
function buildDemoPlayers(): array
{
    $namePools = [
        'FRA' => [['Luc', 'Moreau'], ['Hugo', 'Laurent'], ['Theo', 'Mercier'], ['Nina', 'Roussel'], ['Camille', 'Faure'], ['Louis', 'Garnier'], ['Jade', 'Chevalier'], ['Arthur', 'Bosset']],
        'ESP' => [['Carlos', 'Vega'], ['Diego', 'Marin'], ['Pablo', 'Serrano'], ['Marta', 'Rios'], ['Alvaro', 'Castro'], ['Lucia', 'Navas']],
        'USA' => [['Jordan', 'Blake'], ['Tyler', 'Reed'], ['Morgan', 'Ellis'], ['Casey', 'Brooks'], ['Riley', 'Hayes'], ['Drew', 'Cole']],
        'ITA' => [['Marco', 'Conti'], ['Luca', 'Ferri'], ['Sofia', 'Romano'], ['Andrea', 'Greco'], ['Giulia', 'Marino']],
        'GER' => [['Jonas', 'Weber'], ['Lena', 'Fischer'], ['Max', 'Keller'], ['Anna', 'Vogel']],
        'ARG' => [['Facundo', 'Lopez'], ['Valentin', 'Rojas'], ['Martina', 'Acosta'], ['Tomas', 'Pereyra']],
        'AUS' => [['Jack', 'Murphy'], ['Chloe', 'Bennett'], ['Liam', 'Taylor']],
        'JPN' => [['Ren', 'Tanaka'], ['Yui', 'Sato'], ['Haruto', 'Suzuki']],
        'GBR' => [['Oliver', 'Bennett'], ['Emily', 'Clarke'], ['George', 'Wright']],
        'CAN' => [['Felix', 'Tremblay'], ['Ava', 'Martin']],
        'CHN' => [['Wei', 'Lin'], ['Jing', 'Zhao']],
        'BRA' => [['Rafael', 'Costa'], ['Beatriz', 'Silva']],
        'KOR' => [['Minjun', 'Park']],
    ];

    $players = [];
    $seq = 0;
    $addCountry = function (string $country, int $count, int $rankStart, string $type, string $nameSuffix = '') use (&$players, &$seq, $namePools): void {
        for ($i = 0; $i < $count; $i++) {
            $seq++;
            $pool = $namePools[$country] ?? [["P{$seq}", 'Player']];
            [$first, $last] = $pool[$i % count($pool)];
            $num = $i + 1;
            $suffix = $i >= count($pool) ? " {$num}" : '';
            $players[] = [
                'id' => 'P' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
                'name' => "{$first} {$last}{$suffix}{$nameSuffix}",
                'country' => $country,
                'ranking' => $rankStart + $i + 1,
                'entryType' => $type,
            ];
        }
    };

    // Direct entrants with ranking 1..48 (country clusters create the separation challenge).
    $directPlan = [
        'FRA' => 8, 'ESP' => 6, 'USA' => 6, 'ITA' => 5, 'GER' => 4, 'ARG' => 4,
        'AUS' => 3, 'JPN' => 3, 'GBR' => 3, 'CAN' => 2, 'CHN' => 2, 'BRA' => 2,
    ];
    $rank = 0;
    foreach ($directPlan as $country => $count) {
        $addCountry($country, $count, $rank, 'direct');
        $rank += $count;
    }
    // Qualifiers (separate draw) — unranked-to-low-ranked; distinct display names.
    foreach (['FRA', 'ESP', 'USA', 'ITA', 'GER', 'JPN', 'CHN', 'KOR'] as $i => $country) {
        $addCountry($country, 1, 200 + $i * 7, 'qualifier', ' Q');
    }
    // Lucky losers (separate draw).
    $addCountry('ARG', 1, 260, 'lucky_loser', ' LL');
    $addCountry('AUS', 1, 261, 'lucky_loser', ' LL');

    return $players;
}

try {
    if (isset($options['file'])) {
        $payload = json_decode((string) $options['file'] !== '' && is_file((string) $options['file'])
            ? file_get_contents((string) $options['file'])
            : (string) $options['file'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new DrawException('请求文件不是合法 JSON 对象');
        }
        $players = $payload['players'] ?? [];
        $configArray = $payload['config'] ?? [];
        if (isset($payload['tournament']['name'])) {
            $configArray['tournamentName'] = $payload['tournament']['name'];
        }
    } else {
        $players = buildDemoPlayers();
        $configArray = ['tournamentName' => '2026 网球协会公开赛 (Demo)'];
    }

    if (isset($options['seed'])) {
        $configArray['seed'] = (int) $options['seed'];
    } elseif (!isset($configArray['seed'])) {
        $configArray['seed'] = 20261205; // fixed demo seed -> reproducible output
    }
    if (isset($options['policy'])) {
        $configArray['policy'] = (string) $options['policy'];
    }
    if (isset($options['attempts'])) {
        $configArray['maxAttempts'] = (int) $options['attempts'];
    } elseif (!isset($configArray['maxAttempts'])) {
        $configArray['maxAttempts'] = 12; // CLI default (library default is 24)
    }
    // Demo wants to see the multi-attempt optimisation rather than stop at R1 target.
    if (!isset($configArray['targetEarlyRounds'])) {
        $configArray['targetEarlyRounds'] = null;
    }

    $config = DrawConfig::fromArray($configArray);
    $result = (new DrawEngine())->draw($players, $config);

    if (isset($options['json'])) {
        echo $result->toJson() . "\n";
    } else {
        echo BracketRenderer::render($result);
    }
    exit(0);
} catch (DrawException $e) {
    fwrite(STDERR, "抽签失败: {$e->getMessage()}\n");
    foreach ($e->errors as $err) {
        fwrite(STDERR, "  - {$err}\n");
    }
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, '服务内部错误: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(2);
}
