<?php

declare(strict_types=1);

namespace TennisDraw\Model;

use TennisDraw\DrawException;

/**
 * 一名参赛选手（值对象）。
 *
 * ranking 为世界排名/协会排名数值，越小越强；null 表示无排名（排在最后）。
 * country 使用国家/地区代码（如 CHN、ESP、USA），同国分离按该字段计算。
 */
final class Player
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $country,
        public readonly ?int $ranking = null,
        public readonly string $role = EntryRole::DIRECT,
    ) {
        if ($this->id === '') {
            throw new DrawException('选手 id 不能为空', 'BAD_PLAYER');
        }
        if ($this->name === '') {
            throw new DrawException("选手 {$this->id} 的姓名不能为空", 'BAD_PLAYER');
        }
        if ($this->country === '') {
            throw new DrawException("选手 {$this->id} 的国家/地区不能为空", 'BAD_PLAYER');
        }
        if ($this->ranking !== null && $this->ranking <= 0) {
            throw new DrawException("选手 {$this->id} 的排名必须为正整数", 'BAD_RANKING');
        }
    }

    public static function fromArray(array $a): self
    {
        $ranking = $a['ranking'] ?? null;
        if ($ranking !== null) {
            $ranking = (int) $ranking;
        }
        return new self(
            id: (string) ($a['id'] ?? ''),
            name: (string) ($a['name'] ?? ''),
            country: strtoupper(trim((string) ($a['country'] ?? $a['countryCode'] ?? ''))),
            ranking: $ranking,
            role: EntryRole::normalize($a['role'] ?? EntryRole::DIRECT),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'country' => $this->country,
            'ranking' => $this->ranking,
            'role' => $this->role,
            'roleLabel' => EntryRole::label($this->role),
        ];
    }
}
