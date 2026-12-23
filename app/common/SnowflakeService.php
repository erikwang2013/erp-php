<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace app\common;

use Erikwang2013\Snowflake\Snowflake;
use RuntimeException;
use support\Log;
use support\Redis;
use Throwable;

/**
 * Snowflake ID 生成服务
 * 用于生成全局唯一 BIGINT 主键，替代数据库自增
 *
 * 进程级节点分配（单机多进程 + 跨主机负载均衡）：
 *  - 推荐在 Worker 进程启动时调用 registerProcessNode()，通过
 *    runtime/snowflake/node-0.lock .. node-1023.lock 的文件锁（flock）独占一个本地节点，
 *    锁句柄由 static 持有到进程结束；1024 个节点全部占用时抛 RuntimeException。
 *  - Redis 可用时额外对最终 (worker_id, datacenter_id) 做跨主机租约（SET NX EX，生成时懒续租）：
 *    多台主机共用同一份 .env 时也能自动分配到不同节点；租约丢失会自动重新分配节点。
 *  - Redis 不可用时降级为单机文件锁语义：跨主机部署必须为每台主机设置不同的
 *    SNOWFLAKE_WORKER_ID / SNOWFLAKE_DATACENTER_ID。
 *  - 未走 Worker 启动注册的 CLI/测试场景，回退到 PID 低 10 位映射（nodeIdsForPid）。
 */
class SnowflakeService
{
    /** 节点总数：5 位 worker + 5 位 datacenter */
    private const MAX_NODES = 1024;

    /** 跨主机节点租约 TTL（秒）与续租间隔（秒） */
    private const LEASE_TTL = 300;
    private const LEASE_RENEW_INTERVAL = 60;

    private static ?Snowflake $instance = null;

    private static ?int $pid = null;

    /**
     * 已注册节点的锁文件句柄。必须由 static 持有到进程结束：
     * 句柄一旦被 GC/关闭，flock 即释放，节点会被其他进程抢走。
     *
     * @var resource|null
     */
    private static $lockHandle = null;

    private static ?string $lockDir = null;

    /** 跨主机节点租约（Redis key / 持有者 token）；Redis 不可用时为 null */
    private static ?string $leaseKey = null;
    private static ?string $leaseToken = null;
    private static int $leaseRenewedAt = 0;

    /** Redis 租约可用性探测结果：null=未探测，false=不可用（降级本地锁），true=可用 */
    private static ?bool $leaseSupported = null;

    private static bool $shutdownRegistered = false;

    /**
     * 在 Worker 进程启动时注册独占节点。同一进程重复调用幂等。
     *
     * @param string|null $lockDir 锁目录（测试可注入），默认 runtime_path()/snowflake
     */
    public static function registerProcessNode(?string $lockDir = null): void
    {
        if (self::$lockHandle !== null) {
            self::renewLeaseIfNeeded();

            return;
        }

        $lockDir ??= runtime_path() . '/snowflake';
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
            throw new RuntimeException("Snowflake 节点锁目录创建失败: {$lockDir}");
        }

        $token = (gethostname() ?: 'unknown') . ':' . (getmypid() ?: 0) . ':' . bin2hex(random_bytes(6));
        $config = config('snowflake', []);

        for ($node = 0; $node < self::MAX_NODES; $node++) {
            $path = $lockDir . '/node-' . $node . '.lock';
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                throw new RuntimeException("Snowflake 节点锁文件无法打开: {$path}");
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }

            [$workerId, $datacenterId] = self::nodeIdsForNode(
                $node,
                (int) ($config['worker_id'] ?? 1),
                (int) ($config['datacenter_id'] ?? 1),
            );
            $leaseKey = self::leaseKeyFor($workerId, $datacenterId);
            if (!self::tryClaimLease($leaseKey, $token)) {
                // 该节点已被其他主机租用：释放本地锁继续尝试下一个节点
                flock($handle, LOCK_UN);
                fclose($handle);
                continue;
            }

            self::$lockHandle = $handle;
            self::$lockDir = $lockDir;
            self::$leaseKey = self::$leaseSupported === true ? $leaseKey : null;
            self::$leaseToken = $token;
            self::$leaseRenewedAt = time();
            self::$instance = null;
            self::useNode($node);

            if (!self::$shutdownRegistered) {
                self::$shutdownRegistered = true;
                register_shutdown_function([self::class, 'releaseLeaseOnShutdown']);
            }

            return;
        }

        throw new RuntimeException('Snowflake 节点已耗尽：' . self::MAX_NODES . ' 个节点全部被占用');
    }

    public static function generate(): int
    {
        $pid = getmypid() ?: 0;

        if (self::$instance === null || self::$pid !== $pid) {
            if (self::$lockHandle !== null) {
                // 注册后 fork：子进程需释放继承的句柄并重新抢节点
                $lockDir = self::$lockDir;
                $handle = self::$lockHandle;
                self::$lockHandle = null;
                self::$lockDir = null;
                self::$instance = null;
                // 不释放父进程的 Redis 租约，由子进程重新申请自己的节点
                self::$leaseKey = null;
                self::$leaseToken = null;
                fclose($handle);
                self::registerProcessNode($lockDir);
            } else {
                // 未注册的 CLI/测试：回退 PID 低 10 位映射
                self::useNode($pid & (self::MAX_NODES - 1));
            }
        }
        self::renewLeaseIfNeeded();

        return self::$instance->nextId();
    }

    /**
     * 跨主机节点租约 key（worker_id + datacenter_id 唯一标识一个节点）
     */
    public static function leaseKeyFor(int $workerId, int $datacenterId): string
    {
        return 'erp:snowflake:node:' . ($workerId & 0x1F) . ':' . ($datacenterId & 0x1F);
    }

    /**
     * 申请节点租约：成功或 Redis 不可用时返回 true（后者降级为单机文件锁），
     * 节点已被其他主机占用返回 false。
     */
    private static function tryClaimLease(string $key, string $token): bool
    {
        if (self::$leaseSupported === false) {
            return true;
        }
        $lua = "if redis.call('SET', KEYS[1], ARGV[1], 'NX', 'EX', ARGV[2]) then return 1 end return 0";
        try {
            $result = Redis::rawCommand('EVAL', $lua, 1, $key, $token, self::LEASE_TTL);
            self::$leaseSupported = true;

            return !empty($result);
        } catch (Throwable $e) {
            if (self::$leaseSupported === null) {
                self::$leaseSupported = false;
                Log::warning('Snowflake 节点租约：Redis 不可用，降级为单机文件锁'
                    . '（跨主机部署请确保每台主机 SNOWFLAKE_WORKER_ID / SNOWFLAKE_DATACENTER_ID 不同）: '
                    . $e->getMessage());
            }

            return true;
        }
    }

    /**
     * 懒续租：生成 ID 时顺带检查，到期前续期；租约丢失时重占或轮换节点
     */
    private static function renewLeaseIfNeeded(): void
    {
        if (self::$leaseKey === null || self::$leaseToken === null) {
            return;
        }
        if (time() - self::$leaseRenewedAt < self::LEASE_RENEW_INTERVAL) {
            return;
        }
        self::$leaseRenewedAt = time();

        $renew = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('EXPIRE', KEYS[1], ARGV[2]) else return 0 end";
        try {
            if (!empty(Redis::rawCommand('EVAL', $renew, 1, self::$leaseKey, self::$leaseToken, self::LEASE_TTL))) {
                return;
            }
            // 租约已过期或丢失：先尝试重占原节点
            $reclaim = "if redis.call('SET', KEYS[1], ARGV[1], 'NX', 'EX', ARGV[2]) then return 1 end return 0";
            if (!empty(Redis::rawCommand('EVAL', $reclaim, 1, self::$leaseKey, self::$leaseToken, self::LEASE_TTL))) {
                return;
            }
        } catch (Throwable) {
            // Redis 暂时不可用：保留当前节点，下次生成时重试续租/轮换
            return;
        }

        self::rotateNode();
    }

    /**
     * 租约被其他主机占用：释放本地锁并重新分配一个新节点
     */
    private static function rotateNode(): void
    {
        Log::warning('Snowflake 节点租约丢失，重新分配节点');
        $lockDir = self::$lockDir;
        $handle = self::$lockHandle;
        self::$lockHandle = null;
        self::$lockDir = null;
        self::$leaseKey = null;
        self::$leaseToken = null;
        self::$instance = null;
        self::$pid = null;
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        self::registerProcessNode($lockDir);
    }

    /**
     * 进程退出时释放 Redis 租约（仅当 token 匹配；异常时由 TTL 兜底过期）
     */
    public static function releaseLeaseOnShutdown(): void
    {
        if (self::$leaseKey === null || self::$leaseToken === null) {
            return;
        }
        $key = self::$leaseKey;
        $token = self::$leaseToken;
        self::$leaseKey = null;
        self::$leaseToken = null;
        try {
            $lua = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) else return 0 end";
            Redis::rawCommand('EVAL', $lua, 1, $key, $token);
        } catch (Throwable) {
            // 释放失败由 TTL 自动过期
        }
    }

    /**
     * 把 PID 低 10 位拆成 5+5 位节点号，并叠加主机基础节点号。
     *
     * @return array{0: int, 1: int} [worker_id, datacenter_id]
     */
    public static function nodeIdsForPid(int $pid, int $baseWorker, int $baseDatacenter): array
    {
        return self::nodeIdsForNode($pid & (self::MAX_NODES - 1), $baseWorker, $baseDatacenter);
    }

    private static function useNode(int $node): void
    {
        $config = config('snowflake', []);
        [$workerId, $datacenterId] = self::nodeIdsForNode(
            $node,
            (int)($config['worker_id'] ?? 1),
            (int)($config['datacenter_id'] ?? 1),
        );

        self::$instance = new Snowflake(
            workerId: $workerId,
            datacenterId: $datacenterId,
            epoch: $config['start_timestamp'] ?? null,
        );
        self::$pid = getmypid() ?: 0;
    }

    /**
     * @return array{0: int, 1: int} [worker_id, datacenter_id]
     */
    private static function nodeIdsForNode(int $node, int $baseWorker, int $baseDatacenter): array
    {
        return [
            (($baseWorker & 0x1F) + ($node & 0x1F)) & 0x1F,
            (($baseDatacenter & 0x1F) + ($node >> 5)) & 0x1F,
        ];
    }
}
