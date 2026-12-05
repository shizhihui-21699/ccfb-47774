<?php

declare(strict_types=1);

namespace TennisDraw\Random;

use TennisDraw\DrawException;

/**
 * xorshift128（Marsaglia）+ 32 位掩码实现的可种子化 PRNG。
 *
 * 只用移位/异或/掩码，所有中间值都压在 32 位以内，PHP 64 位整数不会溢出为 float，
 * 跨机器/PHP 版本结果稳定，适合抽签审计复现。它不是密码学安全随机源——
 * 主种子本身由 {@see SecureSeed} 从 CSPRNG 取得，PRNG 只负责把种子展开成可复现序列。
 */
final class XorShiftRng implements Rng
{
    private string $seedHex;

    /** @var int[] 四个 32 位状态字 */
    private array $state;

    public function __construct(string $seedHex)
    {
        $hex = strtolower(trim($seedHex));
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            throw new DrawException('RNG 种子必须是 32 位十六进制字符（128 bit）', 'BAD_RNG_SEED');
        }
        $this->seedHex = $hex;
        $this->state = [];
        for ($i = 0; $i < 4; $i++) {
            $word = hexdec(substr($hex, $i * 8, 8)); // 0..0xffffffff，落在 PHP_INT 范围内
            $this->state[] = $word & 0xffffffff;
        }
        // xorshift 状态不能全零
        if (!array_filter($this->state)) {
            $this->state = [0x12345678, 0x9abcdef0, 0x0fedcba9, 0x87654321];
        }
    }

    public function seedHex(): string
    {
        return $this->seedHex;
    }

    public function fork(string $label, int $nonce = 0): Rng
    {
        $derived = hash('sha256', $this->seedHex . '|' . $label . '|' . $nonce, true);
        return new self(bin2hex(substr($derived, 0, 16)));
    }

    /** 产出一个 32 位无符号整数。 */
    private function nextU32(): int
    {
        [$x, $y, $z, $w] = $this->state;
        $t = ($x ^ (($x << 11) & 0xffffffff)) & 0xffffffff;
        $x = $y;
        $y = $z;
        $z = $w;
        $w = ($w ^ ($w >> 19) ^ $t ^ ($t >> 8)) & 0xffffffff;
        $this->state = [$x, $y, $z, $w];
        return $w;
    }

    public function nextInt(int $maxExclusive): int
    {
        if ($maxExclusive <= 0) {
            throw new DrawException('nextInt 上界必须为正', 'BAD_RNG_RANGE');
        }
        if ($maxExclusive === 1) {
            return 0;
        }
        $modulus = 0x100000000; // 2^32，可放进 PHP 整数
        $limit = $modulus - ($modulus % $maxExclusive);
        do {
            $r = $this->nextU32();
        } while ($r >= $limit);
        return $r % $maxExclusive;
    }

    public function shuffle(array $items): array
    {
        $a = array_values($items);
        $n = count($a);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = $this->nextInt($i + 1);
            [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
        }
        return $a;
    }

    public function pick(array $items): mixed
    {
        $items = array_values($items);
        if ($items === []) {
            throw new DrawException('不能从空集合中取随机项', 'EMPTY_PICK');
        }
        return $items[$this->nextInt(count($items))];
    }
}
