<?php

declare(strict_types=1);

namespace TennisDraw\Storage;

use TennisDraw\Draw\DrawRecord;
use TennisDraw\DrawException;

/**
 * 基于 JSON 文件的仓库：var/draws/{id}.json 与 var/sessions/{id}.json。
 * 不依赖数据库；协会也可以实现 DrawRepository 接口接到 MySQL/Redis。
 */
final class FileDrawRepository implements DrawRepository
{
    private readonly string $dir;

    public function __construct(?string $baseDir = null)
    {
        $baseDir ??= getenv('TENNIS_DRAW_VAR_DIR') ?: (dirname(__DIR__, 2) . '/var');
        $this->dir = rtrim($baseDir, '/');
        foreach (['/draws', '/sessions'] as $sub) {
            if (!is_dir($this->dir . $sub) && !mkdir($this->dir . $sub, 0o775, true) && !is_dir($this->dir . $sub)) {
                throw new DrawException("无法创建存储目录 {$this->dir}{$sub}", 'STORAGE_ERROR');
            }
        }
    }

    public function save(DrawRecord $record): void
    {
        $path = $this->drawPath($record->id);
        $this->writeJson($path, $record->toArray());
    }

    public function find(string $id): ?DrawRecord
    {
        $path = $this->drawPath($id);
        if (!is_file($path)) {
            return null;
        }
        $data = $this->readJson($path);
        return DrawRecord::fromArray($data);
    }

    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir . '/draws/*.json') ?: [] as $path) {
            try {
                $out[] = DrawRecord::fromArray($this->readJson($path));
            } catch (\Throwable) {
                continue;
            }
        }
        usort($out, static fn (DrawRecord $a, DrawRecord $b) => strcmp($b->createdAt, $a->createdAt));
        return $out;
    }

    public function saveSession(string $id, array $state): void
    {
        $this->writeJson($this->sessionPath($id), $state);
    }

    public function findSession(string $id): ?array
    {
        $path = $this->sessionPath($id);
        if (!is_file($path)) {
            return null;
        }
        return $this->readJson($path);
    }

    private function drawPath(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $id)) {
            throw new DrawException("非法记录 id: {$id}", 'BAD_ID');
        }
        return $this->dir . '/draws/' . $id . '.json';
    }

    private function sessionPath(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $id)) {
            throw new DrawException("非法会话 id: {$id}", 'BAD_ID');
        }
        return $this->dir . '/sessions/' . $id . '.json';
    }

    private function writeJson(string $path, array $data): void
    {
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $tmp = $path . '.tmp';
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new DrawException("写入失败: {$path}", 'STORAGE_ERROR');
        }
        rename($tmp, $path);
    }

    private function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new DrawException("读取失败: {$path}", 'STORAGE_ERROR');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new DrawException("JSON 解析失败: {$path}", 'STORAGE_ERROR');
        }
        return $data;
    }
}
