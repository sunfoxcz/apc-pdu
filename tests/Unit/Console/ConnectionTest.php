<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sunfox\ApcPdu\Console\Connection;

final class ConnectionTest extends TestCase
{
    private string $directory;
    private array $original = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/apc-pdu-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $keys = ['PDU_HOST', 'PDU_SNMP_USER', 'PDU_SNMP_AUTH_PASS', 'PDU_SNMP_PRIV_PASS', 'PDU_SNMP_COMMUNITY'];
        foreach ($keys as $key) {
            $this->original[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
        if (is_file($this->directory . '/.env')) {
            unlink($this->directory . '/.env');
        }
        rmdir($this->directory);
    }

    public function testShellOverridesFileAndCredentialsStayLocal(): void
    {
        file_put_contents($this->directory . '/.env', <<<'ENV'
            PDU_HOST=file.invalid
            PDU_SNMP_USER=monitor
            PDU_SNMP_AUTH_PASS='a # $test'
            ENV);
        self::assertSame('file.invalid', Connection::fromDirectory($this->directory, false)->host);
        putenv('PDU_HOST=shell.invalid');
        self::assertSame('shell.invalid', Connection::fromDirectory($this->directory, false)->host);
        self::assertFalse(getenv('PDU_SNMP_AUTH_PASS'));
    }

    public function testV1DoesNotRequireV3Credentials(): void
    {
        putenv('PDU_HOST=test.invalid');
        self::assertSame('test.invalid', Connection::fromDirectory($this->directory, true)->host);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PDU_SNMP_USER');
        Connection::fromDirectory($this->directory, false);
    }

    public function testExecutableLoadsOnlyDataCommandsFromCurrentDirectory(): void
    {
        file_put_contents($this->directory . '/.env', "PDU_SNMP_AUTH_PASS='private-unclosed");
        foreach (['--help' => 0, '--version' => 0, 'status' => 1] as $argument => $expected) {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 3) . '/bin/apc-pdu', $argument],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->directory,
                [],
            );
            self::assertIsResource($process);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame($expected, proc_close($process));
            if ($expected === 0) {
                self::assertStringContainsString('APC PDU', $out);
                self::assertSame('', $err);
            } else {
                self::assertSame('', $out);
                self::assertStringContainsString('.env', $err);
                self::assertStringNotContainsString('private-unclosed', $err);
            }
        }
    }
}
