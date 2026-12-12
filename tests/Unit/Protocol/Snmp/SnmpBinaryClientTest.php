<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduFactory;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpBinaryClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;
use Sunfox\ApcPdu\SnmpBinaryNotFoundException;

class SnmpBinaryClientTest extends TestCase
{
    public function testImplementsInterface(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertInstanceOf(SnmpClientInterface::class, $client);
    }

    public function testImplementsWritableInterface(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertInstanceOf(SnmpWritableClientInterface::class, $client);
    }

    public function testGetHostReturnsHost(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $this->assertSame('192.168.1.100', $client->getHost());
    }

    public function testGetV1BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $result = $client->getV1Batch([], 'public');

        $this->assertSame([], $result);
    }

    public function testGetV3BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpBinaryClient('192.168.1.100');

        $result = $client->getV3Batch(
            [],
            'monitor',
            'authPriv',
            'SHA',
            'authpass',
            'AES',
            'privpass',
        );

        $this->assertSame([], $result);
    }

    public function testSnmpBinaryNotFoundExceptionHasHelpfulMessage(): void
    {
        $exception = new SnmpBinaryNotFoundException('snmpget');

        $this->assertStringContainsString('snmpget', $exception->getMessage());
        $this->assertStringContainsString('not found', $exception->getMessage());
        $this->assertStringContainsString('apt-get install snmp', $exception->getMessage());
    }

    public function testAuthenticationOptionsAndBatchOrderWithFakeBinary(): void
    {
        $this->withBinaries(function (SnmpBinaryClient $client): void {
            $this->assertSame('plain', $client->getV3('.1', 'user', 'noAuthNoPriv', 'SHA', '', 'AES', ''));
            $this->assertSame('authenticated', $client->getV3('.1', 'user', 'authNoPriv', 'SHA', 'pass', 'AES', ''));
            $this->assertSame('private', $client->getV3('.1', 'user', 'authPriv', 'SHA', 'pass', 'AES', 'priv'));
            $this->assertSame(['.1' => '0', '.2' => '42'], $client->getV1Batch([2 => '.1', 4 => '.2'], 'batch'));
            $this->assertSame(420.0, ApcPduFactory::snmpV1('unused')->getDevice(DeviceMetric::Power));
        });
    }

    public function testMissingExecutableReportsTheBinaryName(): void
    {
        $this->expectException(SnmpBinaryNotFoundException::class);
        $this->expectExceptionMessage('snmpget');
        $this->withBinaries(static fn(SnmpBinaryClient $client) => $client->getV1('.1', 'not-found'));
    }

    #[TestWith(['error', 'command failed'])]
    #[TestWith(['timeout', 'timeout'])]
    #[TestWith(['missing', 'object not found'])]
    #[TestWith(['batch', 'expected 1 values, got 2'])]
    public function testFailedGet(string $community, string $reason): void
    {
        $this->expectException(PduException::class);
        $this->expectExceptionMessage($reason);
        $this->withBinaries(static fn(SnmpBinaryClient $client) => $client->getV1('.1', $community));
    }

    public function testSetsPassSingleArgumentsAndDisableRetries(): void
    {
        $this->withBinaries(function (SnmpBinaryClient $client, string $dir): void {
            $client->setV1('.1', 's', "Rack's server", 'private');
            $this->assertSame(
                ['-v1', '-c', 'private', '-t', '1', '-r', '0', 'unused', '.1', 's', "Rack's server"],
                file($dir . '/args', FILE_IGNORE_NEW_LINES),
            );
            $client->setV3('.2', 'i', '2', 'user', 'authPriv', 'SHA', 'auth', 'AES', 'priv');
            $this->assertSame([
                '-v3', '-l', 'authPriv', '-u', 'user', '-a', 'SHA', '-A', 'auth', '-x', 'AES', '-X', 'priv',
                '-t', '1', '-r', '0', 'unused', '.2', 'i', '2',
            ], file($dir . '/args', FILE_IGNORE_NEW_LINES));
        });
    }

    private function withBinaries(callable $test): void
    {
        if (!function_exists('exec') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Requires a POSIX shell and exec().');
        }

        $dir = sys_get_temp_dir() . '/apc-snmp-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = getenv('PATH');
        try {
            file_put_contents($dir . '/snmpget', <<<'SH'
#!/bin/sh
case "$*" in
    *-X*) echo private ;;
    *-A*) echo authenticated ;;
    *not-found*) exit 127 ;;
    *error*) echo denied >&2; exit 1 ;;
    *timeout*) echo Timeout >&2; exit 1 ;;
    *missing*) echo 'No Such Instance currently exists at this OID' ;;
    *batch*) printf '0\n42\n' ;;
    *public*) echo 42 ;;
    *) echo plain ;;
esac
SH
            );
            file_put_contents($dir . '/snmpset', <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > "$PATH/args"
echo ok
SH
            );
            chmod($dir . '/snmpget', 0700);
            chmod($dir . '/snmpset', 0700);
            putenv('PATH=' . $dir);
            $test(new SnmpBinaryClient('unused'), $dir);
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            if (is_file($dir . '/args')) {
                unlink($dir . '/args');
            }
            unlink($dir . '/snmpget');
            unlink($dir . '/snmpset');
            rmdir($dir);
        }
    }
}
