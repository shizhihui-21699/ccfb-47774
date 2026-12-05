<?php

declare(strict_types=1);

namespace TennisDraw\Http;

use TennisDraw\DrawException;
use TennisDraw\Draw\DrawRecord;
use TennisDraw\Draw\DrawService;
use TennisDraw\Draw\StagedDrawSession;
use TennisDraw\Model\DrawRequest;
use TennisDraw\Storage\DrawRepository;

/**
 * 极简 JSON API 路由（无框架依赖）。
 *
 * 路由：
 *   GET  /healthz
 *   POST /api/draws                 一次性抽签
 *   GET  /api/draws                 抽签记录列表
 *   GET  /api/draws/{id}            抽签记录详情
 *   POST /api/draws/{id}/redraw     全新重抽（新主种子，关联 redrawOf）
 *   POST /api/draws/{id}/replay     用记录种子复现并校验
 *   POST /api/draws/{id}/verify      仅校验 checksum
 *   POST /api/sessions               创建仪式分步会话
 *   GET  /api/sessions/{id}          会话进度
 *   POST /api/sessions/{id}/next    抽下一阶段
 *   POST /api/sessions/{id}/rollback   {stageId} 回滚到某阶段之前
 *   POST /api/sessions/{id}/redraw-last 回滚末阶段并用新流重抽
 *   POST /api/sessions/{id}/finalize 完成会话并生成正式记录
 */
final class ApiRouter
{
    private readonly DrawService $service;

    public function __construct(private readonly DrawRepository $repository, ?DrawService $service = null)
    {
        $this->service = $service ?? new DrawService($repository);
    }

    /**
     * @param array<string,mixed>|null $body 已解码的 JSON 请求体
     * @return array{status:int, body:array<string,mixed>}
     */
    public function dispatch(string $method, string $path, ?array $body = null): array
    {
        try {
            $segments = array_values(array_filter(explode('/', trim(parse_url($path, PHP_URL_PATH) ?? '/', '/')), static fn ($s) => $s !== ''));

            if ($method === 'GET' && $segments === ['healthz']) {
                return $this->json(200, ['ok' => true, 'service' => 'tennis-draw', 'schema' => DrawRecord::SCHEMA]);
            }

            // /api/draws...
            if (($segments[0] ?? null) === 'api' && ($segments[1] ?? null) === 'draws') {
                return $this->routeDraws($method, array_slice($segments, 2), $body);
            }
            // /api/sessions...
            if (($segments[0] ?? null) === 'api' && ($segments[1] ?? null) === 'sessions') {
                return $this->routeSessions($method, array_slice($segments, 2), $body);
            }

            return $this->json(404, ['error' => 'NOT_FOUND', 'message' => "未知路由: {$method} {$path}"]);
        } catch (DrawException $e) {
            return $this->json($this->statusFor($e), ['error' => $e->errorCode, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->json(500, ['error' => 'INTERNAL', 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param string[] $seg
     * @param array<string,mixed>|null $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function routeDraws(string $method, array $seg, ?array $body): array
    {
        if ($method === 'POST' && $seg === []) {
            $request = DrawRequest::fromArray($body ?? []);
            $record = $this->service->generate($request);
            return $this->json(201, $record->toArray());
        }
        if ($method === 'GET' && $seg === []) {
            return $this->json(200, ['draws' => array_map(
                static fn (DrawRecord $r) => [
                    'id' => $r->id, 'eventName' => $r->eventName, 'seed' => $r->seed,
                    'createdAt' => $r->createdAt, 'mode' => $r->mode, 'redrawOf' => $r->redrawOf,
                    'drawSize' => $r->config['drawSize'] ?? null,
                    'cost' => $r->cost, 'checksum' => $r->checksum,
                ],
                $this->repository->all()
            )]);
        }
        if (count($seg) >= 1) {
            $id = $seg[0];
            $record = $this->repository->find($id);
            if ($record === null) {
                throw new DrawException("抽签记录不存在: {$id}", 'DRAW_NOT_FOUND');
            }
            $action = $seg[1] ?? null;
            if ($method === 'GET' && $action === null) {
                return $this->json(200, $record->toArray());
            }
            if ($method === 'POST' && $action === 'redraw' && count($seg) === 2) {
                $fresh = $this->service->redraw($record);
                return $this->json(201, $fresh->toArray());
            }
            if ($method === 'POST' && $action === 'replay' && count($seg) === 2) {
                return $this->json(200, $this->service->replay($record));
            }
            if ($method === 'POST' && $action === 'verify' && count($seg) === 2) {
                return $this->json(200, ['id' => $id, 'checksumMatches' => $this->service->verifyChecksum($record)]);
            }
        }
        return $this->json(405, ['error' => 'METHOD_NOT_ALLOWED', 'message' => "不支持的操作: {$method} /api/draws/" . implode('/', $seg)]);
    }

    /**
     * @param string[] $seg
     * @param array<string,mixed>|null $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function routeSessions(string $method, array $seg, ?array $body): array
    {
        if ($method === 'POST' && $seg === []) {
            $session = StagedDrawSession::start(DrawRequest::fromArray($body ?? []));
            $this->repository->saveSession($session->id(), $session->toArray());
            return $this->json(201, $session->status());
        }
        if ($seg === []) {
            return $this->json(404, ['error' => 'NOT_FOUND', 'message' => '会话路由需要会话 id']);
        }
        $id = $seg[0];
        $data = $this->repository->findSession($id);
        if ($data === null) {
            throw new DrawException("抽签会话不存在: {$id}", 'SESSION_NOT_FOUND');
        }
        $session = StagedDrawSession::fromArray($data);
        $action = $seg[1] ?? null;

        if ($method === 'GET' && $action === null) {
            return $this->json(200, $session->status());
        }
        if ($method === 'POST' && $action === 'next' && count($seg) === 2) {
            $stage = $session->next();
            $this->repository->saveSession($id, $session->toArray());
            return $this->json(200, ['status' => $session->status(), 'stage' => $stage]);
        }
        if ($method === 'POST' && $action === 'rollback' && count($seg) === 2) {
            $stageId = (string) ($body['stageId'] ?? '');
            if ($stageId === '') {
                throw new DrawException('rollback 需要 body.stageId', 'BAD_REQUEST');
            }
            $status = $session->rollbackTo($stageId);
            $this->repository->saveSession($id, $session->toArray());
            return $this->json(200, $status);
        }
        if ($method === 'POST' && $action === 'redraw-last' && count($seg) === 2) {
            $stage = $session->redrawLast();
            $this->repository->saveSession($id, $session->toArray());
            return $this->json(200, ['status' => $session->status(), 'stage' => $stage]);
        }
        if ($method === 'POST' && $action === 'finalize' && count($seg) === 2) {
            $record = $session->finalize($this->service, $this->repository);
            return $this->json(201, $record->toArray());
        }
        return $this->json(405, ['error' => 'METHOD_NOT_ALLOWED', 'message' => "不支持的操作: {$method} /api/sessions/" . implode('/', $seg)]);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function json(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private function statusFor(DrawException $e): int
    {
        return match ($e->errorCode) {
            'DRAW_NOT_FOUND', 'SESSION_NOT_FOUND' => 404,
            'INFEASIBLE', 'BATCH_INFEASIBLE', 'LADDER_EXHAUSTED', 'SEARCH_BUDGET',
            'SESSION_COMPLETE', 'SESSION_INCOMPLETE', 'ROLLBACK_TARGET_NOT_FOUND',
            'NOTHING_TO_REDRAW', 'BYE_PAIR_CONFLICT' => 409,
            'VALIDATION_FAILED', 'STORAGE_ERROR' => 500,
            default => 400,
        };
    }
}
