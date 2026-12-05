<?php

declare(strict_types=1);

namespace TennisDraw\Random;

/**
 * 主种子生成：每次正式抽签从操作系统 CSPRNG 取 128 bit，
 * 裁判/任何人都无法预测或预先操纵；种子写入抽签记录供审计复现。
 */
final class SecureSeed
{
    public static function hex(): string
    {
        return bin2hex(random_bytes(16));
    }
}
