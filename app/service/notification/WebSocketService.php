<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */
declare(strict_types=1);

namespace app\service\notification;

use support\Log;
use support\Redis;
use Throwable;
use Workerman\Worker;

class WebSocketService
{
    /** 跨进程/跨节点通知流（每个 WebSocket 进程独立游标读取，互不消费） */
    public const NOTIFY_STREAM = 'erp:ws:notify';

    /** 通知流长度上限（近似裁剪），避免历史消息无限堆积 */
    private const NOTIFY_STREAM_MAXLEN = 1000;

    private static ?Worker $worker = null;

    public static function setWorker(Worker $worker): void
    {
        self::$worker = $worker;
    }

    /**
     * 发布实时通知到 Redis Stream（HTTP 进程调用，由各 WebSocket 节点拉取后推送本节点连接）。
     * 失败仅记日志并返回 false，不影响业务主流程。
     */
    public static function publish(int $userId, array $data): bool
    {
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return false;
        }

        try {
            Redis::xAdd(
                self::NOTIFY_STREAM,
                '*',
                ['user_id' => (string) $userId, 'data' => $payload],
                self::NOTIFY_STREAM_MAXLEN,
                true
            );

            return true;
        } catch (Throwable $e) {
            Log::warning('WebSocket 通知发布失败: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * 读取指定游标之后的实时通知（非破坏性 XREAD，多节点各自读取全量消息）
     *
     * @return array{0: string, 1: list<array{user_id: int, data: array}>}
     */
    public static function fetchNotifications(string $lastId, int $count = 100): array
    {
        $entries = Redis::xRead([self::NOTIFY_STREAM => $lastId], $count);

        return self::parseStreamEntries($entries);
    }

    /**
     * 通知流当前最新消息 ID（进程启动时定位游标，避免重放历史通知）
     */
    public static function latestStreamId(): string
    {
        $entries = Redis::xRevRange(self::NOTIFY_STREAM, '+', '-', 1);
        if (empty($entries)) {
            return '0-0';
        }

        return (string) array_key_first($entries);
    }

    /**
     * 解析 phpredis XREAD 结果：[stream => [id => [user_id, data]]] → [最新ID, 通知列表]
     * 非法消息（user_id 缺失/JSON 损坏）跳过但仍推进游标。
     *
     * @return array{0: string, 1: list<array{user_id: int, data: array}>}
     */
    public static function parseStreamEntries(mixed $entries): array
    {
        $lastId = '';
        $messages = [];
        if (!is_array($entries)) {
            return [$lastId, $messages];
        }
        foreach ($entries as $streamEntries) {
            if (!is_array($streamEntries)) {
                continue;
            }
            foreach ($streamEntries as $id => $fields) {
                if (!is_array($fields)) {
                    continue;
                }
                $lastId = (string) $id;
                $userId = (int) ($fields['user_id'] ?? 0);
                $data = json_decode((string) ($fields['data'] ?? ''), true);
                if ($userId <= 0 || !is_array($data)) {
                    continue;
                }
                $messages[] = ['user_id' => $userId, 'data' => $data];
            }
        }

        return [$lastId, $messages];
    }

    /**
     * Push notification to a specific user via WebSocket.
     * Returns true if sent, false if user is offline.
     */
    public static function pushToUser(int $userId, array $data): bool
    {
        if (!self::$worker) {
            return false;
        }

        $sent = false;
        foreach (self::$worker->connections as $conn) {
            if (isset($conn->userId) && $conn->userId === $userId) {
                $conn->send(json_encode(['type' => 'notification', 'data' => $data]));
                $sent = true;
            }
        }

        return $sent;
    }

    /**
     * Broadcast to all connected clients.
     */
    public static function broadcast(array $data): int
    {
        if (!self::$worker) {
            return 0;
        }
        $count = 0;
        foreach (self::$worker->connections as $conn) {
            $conn->send(json_encode(['type' => 'broadcast', 'data' => $data]));
            $count++;
        }

        return $count;
    }
}
