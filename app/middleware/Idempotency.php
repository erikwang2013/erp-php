<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\middleware;

use support\Log;
use support\Redis;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/**
 * 写请求幂等中间件（基于 Idempotency-Key 请求头）
 *
 * 客户端在 POST/PUT/PATCH/DELETE 携带 Idempotency-Key（或 X-Idempotency-Key）时：
 *  - 首次请求执行并缓存响应（仅状态 < 500 且响应体不超过 MAX_BODY_BYTES）；
 *  - 相同 key + 相同请求指纹（凭据/方法/路径/请求体）重试直接回放首次响应；
 *  - 首次请求仍在处理中或同 key 请求内容不同 → 409；
 *  - 5xx、异常、超大响应不缓存并释放锁，允许重试重新执行；
 *  - 未携带该头的请求行为不变；Redis 故障 fail-open（记录告警，不阻断业务）。
 *
 * 同一 key 的并发请求由 Redis SET NX EX 抢占；处理中锁 LOCK_TTL 秒后自动过期，
 * 防止进程崩溃后该 key 永久卡在处理中状态。
 */
class Idempotency implements MiddlewareInterface
{
    private const METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const KEY_PREFIX = 'erp:idempotency:';

    private const MAX_KEY_LENGTH = 255;

    /** 超过该大小的响应不缓存（避免大响应占满 Redis），释放锁允许重试 */
    private const MAX_BODY_BYTES = 1048576;

    private const DEFAULT_TTL = 86400;

    /** 处理中状态锁定时间（秒），需大于接口最长处理耗时 */
    private const LOCK_TTL = 30;

    public function process(Request $request, callable $handler): Response
    {
        if (!in_array(strtoupper($request->method()), self::METHODS, true)) {
            return $handler($request);
        }

        $idemKey = trim((string) ($request->header('Idempotency-Key', '')
            ?: $request->header('X-Idempotency-Key', '')));
        if ($idemKey === '') {
            return $handler($request);
        }
        if (strlen($idemKey) > self::MAX_KEY_LENGTH) {
            return json(['code' => 400, 'message' => 'Idempotency-Key 过长（最多 255 字符）', 'data' => []])
                ->withStatus(400);
        }

        $storeKey = self::resolveKey($request, $idemKey);
        $requestHash = self::requestHash($request);
        $processing = (string) json_encode(['state' => 'processing', 'hash' => $requestHash]);

        try {
            if (!$this->acquire($storeKey, $processing, self::LOCK_TTL)) {
                return $this->handleExisting($storeKey, $requestHash);
            }
        } catch (\Throwable $e) {
            Log::warning('幂等中间件：Redis 不可用，本次请求跳过幂等保护（fail-open 降级）: '
                . $e->getMessage() . ' | TraceId: ' . trace_id());

            return $handler($request);
        }

        try {
            $response = $handler($request);
        } catch (\Throwable $e) {
            $this->safeRelease($storeKey);
            throw $e;
        }

        $status = $response->getStatusCode();
        $body = $response->rawBody();
        if ($status >= 500 || strlen($body) > self::MAX_BODY_BYTES
            || $response->getHeader('Content-Disposition') !== null) {
            // 服务端错误/大响应/文件下载不缓存：释放锁，重试可重新执行
            $this->safeRelease($storeKey);

            return $response;
        }

        $contentType = $response->getHeader('Content-Type');
        $record = [
            'state' => 'done',
            'hash' => $requestHash,
            'status' => $status,
            'body' => base64_encode($body),
            'content_type' => is_array($contentType) ? (string) ($contentType[0] ?? '') : (string) ($contentType ?? ''),
        ];
        try {
            $this->store($storeKey, (string) json_encode($record, JSON_UNESCAPED_UNICODE), self::ttl());
        } catch (\Throwable $e) {
            Log::warning('幂等中间件：缓存响应失败（本次已正常返回，重试将重新执行）: '
                . $e->getMessage() . ' | TraceId: ' . trace_id());
            $this->safeRelease($storeKey);
        }

        return $response;
    }

    /**
     * 幂等存储 key：凭据/方法/路径/客户端幂等键 的哈希
     */
    public static function resolveKey(Request $request, string $idemKey): string
    {
        $authorization = (string) $request->header('Authorization', '');
        $identity = $authorization !== '' ? hash('sha256', $authorization) : SecurityFilter::clientIp($request);

        return self::KEY_PREFIX . hash(
            'sha256',
            $identity . '|' . strtoupper($request->method()) . '|' . $request->path() . '|' . $idemKey
        );
    }

    /**
     * 请求内容指纹：同 key 不同方法/路径/请求体视为冲突
     */
    public static function requestHash(Request $request): string
    {
        return hash('sha256', strtoupper($request->method()) . '|' . $request->path() . '|' . $request->rawBody());
    }

    /**
     * key 已存在：回放已完成响应，或拒绝处理中/内容不一致的请求
     */
    private function handleExisting(string $storeKey, string $requestHash): Response
    {
        try {
            $existing = $this->read($storeKey);
        } catch (\Throwable $e) {
            Log::warning('幂等中间件：读取幂等记录失败（fail-open 降级）: '
                . $e->getMessage() . ' | TraceId: ' . trace_id());

            return self::conflict('幂等状态暂时不可用，请稍后重试');
        }
        $record = $existing !== null ? json_decode($existing, true) : null;
        if (!is_array($record)) {
            // 并发过期/删除竞态：按处理中拒绝，客户端重试即可
            return self::conflict('相同幂等键的请求正在处理中，请稍后重试')->withHeaders(['Retry-After' => '1']);
        }
        if (($record['hash'] ?? '') !== $requestHash) {
            return self::conflict('幂等键已被用于不同的请求内容');
        }
        if (($record['state'] ?? '') !== 'done') {
            return self::conflict('相同幂等键的请求正在处理中，请稍后重试')->withHeaders(['Retry-After' => '1']);
        }

        $headers = ['Idempotent-Replayed' => 'true'];
        if (($record['content_type'] ?? '') !== '') {
            $headers['Content-Type'] = (string) $record['content_type'];
        }

        return new Response(
            (int) ($record['status'] ?? 200),
            $headers,
            (string) base64_decode((string) ($record['body'] ?? ''), true)
        );
    }

    private function safeRelease(string $storeKey): void
    {
        try {
            $this->release($storeKey);
        } catch (\Throwable $e) {
            Log::warning('幂等中间件：释放幂等锁失败（锁将在 LOCK_TTL 后自动过期）: '
                . $e->getMessage() . ' | TraceId: ' . trace_id());
        }
    }

    private static function conflict(string $message): Response
    {
        return json(['code' => 409, 'message' => $message, 'data' => []])->withStatus(409);
    }

    private static function ttl(): int
    {
        return max(60, (int) (getenv('IDEMPOTENCY_TTL') ?: self::DEFAULT_TTL));
    }

    protected function acquire(string $key, string $payload, int $ttl): bool
    {
        $lua = "if redis.call('SET', KEYS[1], ARGV[1], 'NX', 'EX', ARGV[2]) then return 1 else return 0 end";

        return !empty(Redis::rawCommand('EVAL', $lua, 1, $key, $payload, $ttl));
    }

    protected function read(string $key): ?string
    {
        $value = Redis::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function store(string $key, string $payload, int $ttl): void
    {
        Redis::setEx($key, $ttl, $payload);
    }

    protected function release(string $key): void
    {
        Redis::del($key);
    }
}
