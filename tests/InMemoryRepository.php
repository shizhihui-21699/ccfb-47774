<?php

declare(strict_types=1);

namespace TennisDraw\Tests;

use TennisDraw\Draw\DrawRecord;
use TennisDraw\Storage\DrawRepository;

/** 测试用内存仓库。 */
final class InMemoryRepository implements DrawRepository
{
    /** @var array<string,DrawRecord> */
    public array $records = [];
    /** @var array<string,array> */
    public array $sessions = [];

    public function save(DrawRecord $record): void
    {
        $this->records[$record->id] = $record;
    }

    public function find(string $id): ?DrawRecord
    {
        return $this->records[$id] ?? null;
    }

    public function all(): array
    {
        return array_values($this->records);
    }

    public function saveSession(string $id, array $state): void
    {
        $this->sessions[$id] = $state;
    }

    public function findSession(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }
}
