<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

declare(strict_types=1);

namespace tests\Integration;

use app\common\SnowflakeService;
use Erikwang2013\Snowflake\Snowflake;
use PHPUnit\Framework\Attributes\Group;
use support\Redis;

/**
 * Snowflake 跨主机节点租约集成测试（--group=integration）
 *
 * 两个子进程使用**不同锁目录**（模拟两台主机、各自本地 flock 都从 node-0 开始），
 * 共用同一 Redis 时，Redis 租约必须保证它们拿到不同的 (worker_id, datacenter_id)。
 * 未配置 TEST_REDIS_HOST 时整类优雅跳过。
 */
#[Group('integration')]
class SnowflakeLeaseIntegrationTest extends IntegrationTestCase
{
    private static array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireTestRedis();
    }

    protected function tearDown(): void
    {
        foreach (self::$dirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        self::$dirs = [];
        parent::tearDown();
    }

    public function testDifferentHostsWithSameEnvGetDistinctNodes(): void
    {
        $dirs = [];
        foreach (['a', 'b'] as $suffix) {
            $dir = __DIR__ . '/../tmp/snowflake-lease-' . $suffix . '-' . bin2hex(random_bytes(4));
            self::assertTrue(mkdir($dir, 0755, true) || is_dir($dir));
            $dirs[] = $dir;
            self::$dirs[] = $dir;
        }

        $code = sprintf(
            'require %s;'
            . '$dir = %s;'
            . 'file_put_contents($dir . "/ready-" . getmypid() . ".txt", "1");'
            . '$deadline = microtime(true) + 15;'
            . 'while (!is_file($dir . "/go") && microtime(true) < $deadline) { usleep(10000); }'
            . '\\app\\common\\SnowflakeService::registerProcessNode($dir);'
            . 'usleep(500000);'
            . 'echo \\app\\common\\SnowflakeService::generate();',
            var_export(__DIR__ . '/../bootstrap.php', true),
            var_export($dir, true)
        );
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $procs = [];
        $pipes = [];
        try {
            foreach ($dirs as $i => $dir) {
                $procs[$i] = proc_open([PHP_BINARY, '-r', $code], $descriptors, $pipes[$i]);
                $this->assertIsResource($procs[$i]);
            }

            $deadline = microtime(true) + 15;
            do {
                clearstatcache();
                $readyA = glob($dirs[0] . '/ready-*.txt') ?: [];
                $readyB = glob($dirs[1] . '/ready-*.txt') ?: [];
                if (count($readyA) >= 1 && count($readyB) >= 1) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            touch($dirs[0] . '/go');
            touch($dirs[1] . '/go');

            $outputs = [];
            foreach ($procs as $i => $proc) {
                $outputs[$i] = (string) stream_get_contents($pipes[$i][1]);
                $err = (string) stream_get_contents($pipes[$i][2]);
                fclose($pipes[$i][1]);
                fclose($pipes[$i][2]);
                $exit = proc_close($proc);
                $this->assertSame(0, $exit, "child {$i} stderr: {$err}");
                $this->assertSame(1, preg_match('/\d{15,}/', $outputs[$i]), "child {$i} 未输出 ID: {$outputs[$i]}");
            }
        } finally {
            foreach ($procs as $proc) {
                if (is_resource($proc)) {
                    proc_terminate($proc);
                    proc_close($proc);
                }
            }
        }

        $nodeIds = [];
        foreach ($outputs as $output) {
            preg_match('/\d{15,}/', $output, $match);
            $parsed = Snowflake::parse((int) $match[0], (int) config('snowflake.start_timestamp'));
            $nodeIds[] = $parsed['worker_id'] . ':' . $parsed['datacenter_id'];
        }

        $this->assertNotSame($nodeIds[0], $nodeIds[1], '不同主机（不同锁目录）共用同一 .env 也必须分配到不同节点');
        [$worker0, $datacenter0] = array_map('intval', explode(':', $nodeIds[0]));
        $this->assertSame(
            0,
            (int) Redis::exists(SnowflakeService::leaseKeyFor($worker0, $datacenter0)),
            '子进程退出时应释放 Redis 节点租约（仅凭 TTL 兜底会在 5 分钟内耗尽节点）'
        );
    }
}
