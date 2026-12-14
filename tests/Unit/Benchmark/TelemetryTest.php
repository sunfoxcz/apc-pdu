<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Benchmark;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TelemetryTest extends TestCase
{
    #[TestWith(['telemetry', 4, 102])]
    #[TestWith(['inventory', 6, 169])]
    #[TestWith(['snapshot', 13, 330])]
    public function testDryRun(string $profile, int $calls, int $unique): void
    {
        [$exit, $output] = $this->runCli(['--dry-run', "--profile=$profile", '--warm']);
        self::assertSame(0, $exit);
        [$cold, $warm] = array_map(
            static fn($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($output)),
        );
        self::assertSame('simulation', $cold['mode']);
        self::assertSame('FreeDsx', $cold['backend']);
        self::assertSame(3, $cold['batches'][0]['requested']);
        self::assertSame('capabilities', $cold['batches'][0]['operation']);
        self::assertSame($calls + 1, $cold['adapterCalls']);
        self::assertTrue($warm['complete']);
        self::assertTrue($warm['warm']);
        self::assertSame($calls, $warm['adapterCalls']);
        self::assertSame($unique, $warm['uniqueRequested']);
    }

    #[TestWith(['--live'])]
    #[TestWith(['--backend=freedsx'])]
    #[TestWith(['--live', '--call-budget=5', '--seconds=20'])]
    #[TestWith(['--dry-run', '--live'])]
    #[TestWith(['--call-budget=1'])]
    public function testRefuseInvalidWorkloads(string ...$arguments): void
    {
        [$exit] = $this->runCli($arguments);
        self::assertSame(1, $exit);
    }

    private function runCli(array $arguments): array
    {
        $script = dirname(__DIR__, 3) . '/bin/benchmark-telemetry';
        $process = proc_open(
            [PHP_BINARY, '-n', '-d', 'disable_functions=stream_socket_client,fsockopen', $script, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $output];
    }
}
