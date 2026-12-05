<?php

declare(strict_types=1);

use TennisDraw\Model\Player;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\DrawRequest;

/**
 * 测试夹具工厂。
 */
final class Fixtures
{
    /**
     * 生成 $n 名选手，排名 1..$n。
     *
     * @param array<string,int> $countryPlan 国家代码 => 人数（总和应等于 $n；不足补唯一国家）
     * @param array<string,string> $roles playerId 前缀/序号 => role（按排名序号 1-based）
     * @return Player[]
     */
    public static function players(int $n, array $countryPlan = [], array $roles = []): array
    {
        $players = [];
        $rank = 1;
        $countryPool = [];
        foreach ($countryPlan as $country => $count) {
            for ($i = 0; $i < $count; $i++) {
                $countryPool[] = $country;
            }
        }
        for ($i = 1; $i <= $n; $i++) {
            $country = $countryPool[$i - 1] ?? ('C' . str_pad((string) $i, 3, '0', STR_PAD_LEFT));
            $role = $roles[$i] ?? 'direct';
            $players[] = new Player(
                id: 'p' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                name: '选手' . $i,
                country: $country,
                ranking: $i,
                role: $role,
            );
        }
        return $players;
    }

    public static function request(
        int $drawSize,
        array $players,
        ?int $seedCount = null,
        int $depth = 1,
        bool $optimize = false,
        ?string $seed = '00000000000000000000000000000001',
        array $extra = [],
    ): DrawRequest {
        $config = new DrawConfig(
            drawSize: $drawSize,
            seedCount: $seedCount,
            targetProtectionDepth: $depth,
            optimize: $optimize,
            optimizerPasses: (int) ($extra['passes'] ?? 6),
            optimizerRestarts: (int) ($extra['restarts'] ?? 2),
            searchNodeLimit: 20_000,
        );
        return new DrawRequest(
            eventName: '测试赛事 ' . $drawSize . '-' . count($players),
            config: $config,
            players: $players,
            luckyLoserPool: $extra['llPool'] ?? [],
            seed: $seed,
            eventId: $extra['eventId'] ?? 'evt-test',
        );
    }

    /** 32 签 / 28 人示例的内存版本（与 examples/sample_request.json 同构但更小依赖）。 */
    public static function sample32(): DrawRequest
    {
        $plan = ['CHN' => 7, 'ESP' => 4, 'USA' => 4, 'FRA' => 3, 'ARG' => 3, 'GBR' => 2, 'JPN' => 2, 'ITA' => 2, 'GER' => 1];
        $roles = [17 => 'qualifier', 19 => 'qualifier', 20 => 'qualifier', 23 => 'lucky_loser', 24 => 'qualifier', 25 => 'lucky_loser', 26 => 'qualifier', 27 => 'lucky_loser', 28 => 'qualifier'];
        return self::request(32, self::players(28, $plan, $roles), seedCount: 8, depth: 1, optimize: true,
            seed: '0123456789abcdef0123456789abcdef', extra: ['passes' => 12, 'restarts' => 3]);
    }
}
