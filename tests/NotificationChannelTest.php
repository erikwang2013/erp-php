<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
declare(strict_types=1);

namespace tests;

use app\service\notification\WebSocketService;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

/**
 * 通知基础设施：WebSocketService 推送
 * - WebSocketService: 无 worker 时静默失败；有 worker 时按 userId 定向推送/广播
 */
class NotificationChannelTest extends TestCase
{
    /* ======================== WebSocketService ======================== */

    public function testPushToUserWithoutWorkerReturnsFalse(): void
    {
        $this->assertFalse(WebSocketService::pushToUser(1, ['a' => 1]));
    }

    public function testBroadcastWithoutWorkerReturnsZero(): void
    {
        $this->assertSame(0, WebSocketService::broadcast(['a' => 1]));
    }

    public function testPushToUserTargetsMatchingConnectionOnly(): void
    {
        $sent = new Collector();
        $worker = new FakeWorker([
            $this->fakeConn(1, $sent),
            $this->fakeConn(2, $sent),
            $this->fakeConn(1, $sent),
        ]);
        $this->injectWorker($worker);

        try {
            $ok = WebSocketService::pushToUser(1, ['msg' => 'hi']);
            $this->assertTrue($ok);
            $this->assertCount(2, $sent->messages);
            $this->assertSame('notification', json_decode($sent->messages[0], true)['type']);
            $this->assertSame(['msg' => 'hi'], json_decode($sent->messages[0], true)['data']);
        } finally {
            $this->injectWorker(null);
        }
    }

    public function testPushToUserReturnsFalseWhenUserOffline(): void
    {
        $sent = new Collector();
        $worker = new FakeWorker([$this->fakeConn(9, $sent)]);
        $this->injectWorker($worker);

        try {
            $this->assertFalse(WebSocketService::pushToUser(42, ['msg' => 'hi']));
            $this->assertSame([], $sent->messages);
        } finally {
            $this->injectWorker(null);
        }
    }

    public function testBroadcastCountsAllConnections(): void
    {
        $sent = new Collector();
        $worker = new FakeWorker([$this->fakeConn(1, $sent), $this->fakeConn(2, $sent)]);
        $this->injectWorker($worker);

        try {
            $count = WebSocketService::broadcast(['msg' => 'all']);
            $this->assertSame(2, $count);
            $this->assertCount(2, $sent->messages);
            $this->assertSame('broadcast', json_decode($sent->messages[0], true)['type']);
        } finally {
            $this->injectWorker(null);
        }
    }

    public function testParseStreamEntriesDecodesAndSkipsInvalid(): void
    {
        $entries = [
            WebSocketService::NOTIFY_STREAM => [
                '1-0' => ['user_id' => '1', 'data' => '{"id":10,"title":"hi"}'],
                '2-0' => ['user_id' => '0', 'data' => '{}'], // user_id 非法：跳过但推进游标
                '3-0' => ['user_id' => '2', 'data' => 'not-json'], // JSON 损坏：跳过
                '4-0' => ['user_id' => '3', 'data' => '{"id":11}'],
            ],
        ];

        [$lastId, $messages] = WebSocketService::parseStreamEntries($entries);

        $this->assertSame('4-0', $lastId, '游标应推进到最后一条消息');
        $this->assertCount(2, $messages, '非法消息应被跳过');
        $this->assertSame(1, $messages[0]['user_id']);
        $this->assertSame(['id' => 10, 'title' => 'hi'], $messages[0]['data']);
        $this->assertSame(3, $messages[1]['user_id']);
        $this->assertSame(['id' => 11], $messages[1]['data']);
    }

    public function testParseStreamEntriesHandlesEmpty(): void
    {
        [$lastId, $messages] = WebSocketService::parseStreamEntries(false);

        $this->assertSame('', $lastId);
        $this->assertSame([], $messages);
    }

    /* ======================== helpers ======================== */

    private function fakeConn(int $userId, Collector $sent): FakeConnection
    {
        return new FakeConnection($userId, $sent);
    }

    private function injectWorker(?Worker $worker): void
    {
        $prop = new \ReflectionProperty(WebSocketService::class, 'worker');
        $prop->setAccessible(true);
        $prop->setValue(null, $worker);
    }
}

/**
 * Worker 测试替身：Workerman\Worker::$connections 为受保护静态属性，
 * 子类以实例属性暴露，供单测注入连接集合
 */
class FakeWorker extends Worker
{
    public array $connections = [];

    public function __construct(array $connections = [])
    {
        $this->connections = $connections;
    }
}

/**
 * send() 载荷收集器：多个连接共享同一实例
 */
class Collector
{
    public array $messages = [];
}

/**
 * WebSocket 连接替身：send() 写入共享收集器
 */
class FakeConnection
{
    public int $userId;

    private Collector $collector;

    public function __construct(int $userId, Collector $collector)
    {
        $this->userId = $userId;
        $this->collector = $collector;
    }

    public function send(string $payload): void
    {
        $this->collector->messages[] = $payload;
    }
}
