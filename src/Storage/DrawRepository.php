<?php

declare(strict_types=1);

namespace TennisDraw\Storage;

use TennisDraw\Draw\DrawRecord;

/**
 * 抽签记录仓库接口（文件实现见 {@see FileDrawRepository}；测试可用内存实现）。
 */
interface DrawRepository
{
    public function save(DrawRecord $record): void;

    public function find(string $id): ?DrawRecord;

    /** @return DrawRecord[] 按创建时间/文件名倒序 */
    public function all(): array;

    /** 持久化的仪式会话状态（可选能力，HTTP 会话接口使用）。 */
    public function saveSession(string $id, array $state): void;

    public function findSession(string $id): ?array;
}
