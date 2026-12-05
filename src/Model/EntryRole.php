<?php

declare(strict_types=1);

namespace TennisDraw\Model;

/**
 * 参赛身份（抽签批次）。
 *
 * - direct：报名截止后按排名进入正赛的直接参赛选手（含按排名产生的种子）；
 * - qualifier：资格赛晋级者，位置在独立批次另抽；
 * - lucky_loser：幸运落败者，位置在独立批次另抽（也可用于赛后替补流程）。
 */
final class EntryRole
{
    public const DIRECT = 'direct';
    public const QUALIFIER = 'qualifier';
    public const LUCKY_LOSER = 'lucky_loser';

    public const ALL = [self::DIRECT, self::QUALIFIER, self::LUCKY_LOSER];

    public static function label(string $role): string
    {
        return match ($role) {
            self::DIRECT => '直接参赛',
            self::QUALIFIER => '资格赛晋级',
            self::LUCKY_LOSER => '幸运落败',
            default => $role,
        };
    }

    public static function normalize(mixed $role): string
    {
        $role = is_string($role) ? strtolower(trim($role)) : self::DIRECT;
        // 容错别名
        return match ($role) {
            'direct', 'd', 'main', '正赛', '直接' => self::DIRECT,
            'qualifier', 'q', 'qf', '资格赛', '预选赛' => self::QUALIFIER,
            'lucky_loser', 'll', 'lucky-loser', 'luckyloser', '幸运落败', ' Lucky Loser' => self::LUCKY_LOSER,
            default => throw new \TennisDraw\DrawException("未知参赛身份: {$role}", 'BAD_ROLE'),
        };
    }
}
