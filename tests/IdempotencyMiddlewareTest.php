<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace tests;

use app\middleware\Idempotency;
use PHPUnit\Framework\TestCase;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * 写请求幂等中间件（Idempotency-Key）内存存储测试：
 * 无 key 透传、同 key 回放、同 key 不同体拒绝、处理中 409、5xx/异常释放锁、
 * Redis 故障 fail-open、超长 key 拒绝。
 */
class IdempotencyMiddlewareTest extends TestCase
{
    public function testRequestsWithoutKeyPassThrough(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = $this->okHandler($calls);

        $middleware->process($this->makeRequest('POST', '/admin/v1/order', '{"a":1}'), $handler);
        $middleware->process($this->makeRequest('POST', '/admin/v1/order', '{"a":1}'), $handler);

        $this->assertSame(2, $calls, '未携带 Idempotency-Key 时不应缓存，请求照常执行');
        $this->assertSame([], $middleware->data);
    }

    public function testDuplicateKeyReplaysStoredResponse(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = $this->okHandler($calls, '{"code":0,"data":{"id":7}}');

        $first = $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-1']),
            $handler
        );
        $second = $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-1']),
            $handler
        );

        $this->assertSame(1, $calls, '相同幂等键重试不应再次执行业务');
        $this->assertSame($first->rawBody(), $second->rawBody());
        $this->assertSame($first->getStatusCode(), $second->getStatusCode());
        $this->assertSame('true', $second->getHeader('Idempotent-Replayed'));
        $this->assertSame('application/json', $second->getHeader('Content-Type'));
    }

    public function testSameKeyDifferentBodyRejected(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = $this->okHandler($calls);

        $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-2']),
            $handler
        );
        $res = $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":2}', ['Idempotency-Key' => 'k-2']),
            $handler
        );

        $this->assertSame(1, $calls, '同 key 不同请求体不得再次执行');
        $this->assertSame(409, $res->getStatusCode());
        $this->assertStringContainsString('不同', $res->rawBody());
    }

    public function testProcessingKeyRejectedWith409(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $request = $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-3']);
        $middleware->data[Idempotency::resolveKey($request, 'k-3')] = (string) json_encode([
            'state' => 'processing',
            'hash' => Idempotency::requestHash($request),
        ]);

        $res = $middleware->process($request, $this->okHandler($calls));

        $this->assertSame(0, $calls);
        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame('1', $res->getHeader('Retry-After'));
        $this->assertStringContainsString('处理中', $res->rawBody());
    }

    public function testServerErrorNotCached(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = static function (Request $request) use (&$calls): Response {
            $calls++;

            return $calls === 1
                ? new Response(500, ['Content-Type' => 'application/json'], '{"code":500}')
                : new Response(200, ['Content-Type' => 'application/json'], '{"code":0}');
        };
        $make = fn () => $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-4']);

        $first = $middleware->process($make(), $handler);
        $second = $middleware->process($make(), $handler);
        $third = $middleware->process($make(), $handler);

        $this->assertSame(500, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode(), '5xx 不缓存，重试应重新执行');
        $this->assertSame(2, $calls);
        $this->assertSame(200, $third->getStatusCode(), '成功响应应被缓存回放');
        $this->assertSame(2, $calls);
        $this->assertSame('true', $third->getHeader('Idempotent-Replayed'));
    }

    public function testExceptionReleasesLock(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = static function (Request $request) use (&$calls): Response {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('boom');
            }

            return new Response(200, ['Content-Type' => 'application/json'], '{"code":0}');
        };
        $make = fn () => $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-5']);

        try {
            $middleware->process($make(), $handler);
            $this->fail('首次异常应向上抛出');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $res = $middleware->process($make(), $handler);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame(2, $calls, '异常后应释放锁，允许重试重新执行');
    }

    public function testRedisFailureFailsOpen(): void
    {
        $middleware = new MemoryIdempotency();
        $middleware->failRedis = true;
        $calls = 0;

        $res = $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => 'k-6']),
            $this->okHandler($calls)
        );

        $this->assertSame(200, $res->getStatusCode(), 'Redis 不可用时 fail-open 放行');
        $this->assertSame(1, $calls);
    }

    public function testTooLongKeyRejected(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;

        $res = $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', ['Idempotency-Key' => str_repeat('a', 256)]),
            $this->okHandler($calls)
        );

        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame(0, $calls);
    }

    public function testDifferentCredentialsDoNotShareKey(): void
    {
        $middleware = new MemoryIdempotency();
        $calls = 0;
        $handler = $this->okHandler($calls);

        $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', [
                'Idempotency-Key' => 'shared',
                'Authorization' => 'Bearer user-a',
            ]),
            $handler
        );
        $middleware->process(
            $this->makeRequest('POST', '/admin/v1/order', '{"a":1}', [
                'Idempotency-Key' => 'shared',
                'Authorization' => 'Bearer user-b',
            ]),
            $handler
        );

        $this->assertSame(2, $calls, '不同用户使用相同 Idempotency-Key 应互相隔离');
    }

    /* ======================== helpers ======================== */

    private function okHandler(int &$calls, string $body = '{"code":0}', string $contentType = 'application/json'): \Closure
    {
        return static function (Request $request) use (&$calls, $body, $contentType): Response {
            $calls++;

            return new Response(200, ['Content-Type' => $contentType], $body);
        };
    }

    private function makeRequest(string $method, string $path, string $body, array $headers = []): Request
    {
        $headers += ['Authorization' => 'Bearer test-token'];
        if ($body !== '' && !isset($headers['Content-Type'])) {
            $headers['Content-Type'] = 'application/json';
        }
        $headers['Content-Length'] = (string) strlen($body);

        $buffer = "{$method} {$path} HTTP/1.1\r\nHost: localhost\r\n";
        foreach ($headers as $name => $value) {
            $buffer .= "{$name}: {$value}\r\n";
        }

        return new Request($buffer . "\r\n" . $body);
    }
}

/** 内存版幂等存储：覆写 Redis 存取钩子 */
class MemoryIdempotency extends Idempotency
{
    /** @var array<string, string> */
    public array $data = [];

    public bool $failRedis = false;

    protected function acquire(string $key, string $payload, int $ttl): bool
    {
        if ($this->failRedis) {
            throw new \RuntimeException('redis down');
        }
        if (array_key_exists($key, $this->data)) {
            return false;
        }
        $this->data[$key] = $payload;

        return true;
    }

    protected function read(string $key): ?string
    {
        if ($this->failRedis) {
            throw new \RuntimeException('redis down');
        }

        return $this->data[$key] ?? null;
    }

    protected function store(string $key, string $payload, int $ttl): void
    {
        if ($this->failRedis) {
            throw new \RuntimeException('redis down');
        }
        $this->data[$key] = $payload;
    }

    protected function release(string $key): void
    {
        if ($this->failRedis) {
            throw new \RuntimeException('redis down');
        }
        unset($this->data[$key]);
    }
}
