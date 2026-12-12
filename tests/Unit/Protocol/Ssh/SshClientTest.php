<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Ssh;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduFactory;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Ssh\SshClient;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[RequiresPhpExtension('ssh2')]
final class SshClientTest extends TestCase
{
    protected function setUp(): void
    {
        require __DIR__ . '/SshFunctions.php';
    }

    #[TestWith(['unused', 22, 'test', 'Failed to connect'])]
    #[TestWith(['unused', 2222, 'invalid', 'authentication failed'])]
    #[TestWith(['no-shell', 2222, 'test', 'Failed to open SSH shell'])]
    public function testConnectionErrors(string $host, int $port, string $password, string $error): void
    {
        $client = new SshClient($host, 'monitor', $password, $port);
        $this->expectException(PduException::class);
        $this->expectExceptionMessage($error);
        $client->execute('devReading power');
    }

    public function testFactoryReadsFromShell(): void
    {
        $pdu = ApcPduFactory::ssh('unused', 'monitor', 'test', port: 2222);
        $this->assertSame(250.0, $pdu->getDevice(DeviceMetric::Power));
    }

    public function testIncompleteCommandDiscardsShell(): void
    {
        $client = new SshClient('unused', 'monitor', 'test', 2222);
        $this->assertSame('unused', $client->getHost());
        $this->assertStringStartsWith("devReading power\n", $client->execute('devReading power'));
        try {
            $client->execute('short');
            $this->fail('An incomplete SSH command must fail');
        } catch (PduException $e) {
            $this->assertSame('Failed to send SSH command', $e->getMessage());
        }
        $this->assertStringStartsWith("devReading power\n", $client->execute('devReading power'));
    }
}
