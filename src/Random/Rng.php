<?php

declare(strict_types=1);

namespace TennisDraw\Random;

/**
 * 抽签使用的随机源。
 *
 * 公平性约定：
 * - 每次抽签的主种子由 CSPRNG（random_bytes）生成并随抽签记录持久化；
 * - 所有抽签步骤只通过本接口取随机数，因此给定主种子与相同输入可以逐位复现；
 * - fork() 为每个抽签阶段/每次重抽派生独立子流，保证阶段之间、重抽之间互不串扰，
 *   且回溯消耗的随机数不会影响其它阶段的序列。
 */
interface Rng
{
    /** 返回 [0, $maxExclusive) 内的均匀整数（拒绝采样，无取模偏差）。 */
    public function nextInt(int $maxExclusive): int;

    /** Fisher–Yates 均匀洗牌，返回新数组（键会被重置为 0..n-1）。 */
    public function shuffle(array $items): array;

    /** 从非空列表中等概率取一个元素。 */
    public function pick(array $items): mixed;

    /**
     * 派生确定性子流。相同 ($label, $nonce) 永远得到相同子流；
     * $nonce 用于“回滚后重抽同一阶段”，每次重抽 +1 即得到全新独立序列。
     */
    public function fork(string $label, int $nonce = 0): Rng;

    /** 本流的十六进制种子（审计/复现用）。 */
    public function seedHex(): string;
}
