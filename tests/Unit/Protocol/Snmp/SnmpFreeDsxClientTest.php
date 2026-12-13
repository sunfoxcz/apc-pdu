<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use FreeDSx\Snmp\Exception\ConnectionException;
use FreeDSx\Snmp\Exception\SnmpRequestException;
use FreeDSx\Snmp\Oid;
use FreeDSx\Snmp\OidList;
use FreeDSx\Snmp\SnmpClient;
use FreeDSx\Snmp\Value\IntegerValue;
use FreeDSx\Snmp\Value\StringValue;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;
use Sunfox\ApcPdu\SnmpFreeDsxNotFoundException;

class SnmpFreeDsxClientTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testConstructorThrowsExceptionWhenLibraryNotAvailable(): void
    {
        // Load our adapter, then simulate an installation without the optional dependency.
        $this->assertTrue(class_exists(SnmpFreeDsxClient::class));
        $this->assertTrue(class_exists(SnmpFreeDsxNotFoundException::class));
        $this->assertFalse(class_exists(SnmpClient::class, false));
        $this->expectException(SnmpFreeDsxNotFoundException::class);
        $this->expectExceptionMessage('FreeDSx SNMP library not found. Install it with: composer require freedsx/snmp');

        $loaders = spl_autoload_functions();
        try {
            foreach ($loaders as $loader) {
                spl_autoload_unregister($loader);
            }
            new SnmpFreeDsxClient('unused');
        } finally {
            foreach ($loaders as $loader) {
                spl_autoload_register($loader);
            }
        }
    }

    public function testImplementsInterface(): void
    {
        $client = new SnmpFreeDsxClient('192.168.1.100');

        $this->assertInstanceOf(SnmpClientInterface::class, $client);
    }

    public function testImplementsWritableInterface(): void
    {
        $client = new SnmpFreeDsxClient('192.168.1.100');

        $this->assertInstanceOf(SnmpWritableClientInterface::class, $client);
    }

    public function testGetHostReturnsHost(): void
    {
        $client = new SnmpFreeDsxClient('192.168.1.100');

        $this->assertSame('192.168.1.100', $client->getHost());
    }

    public function testGetV1BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpFreeDsxClient('192.168.1.100');

        $result = $client->getV1Batch([], 'public');

        $this->assertSame([], $result);
    }

    public function testGetV3BatchEmptyArrayReturnsEmpty(): void
    {
        $client = new SnmpFreeDsxClient('192.168.1.100');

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

    public function testV3ReusesTheClientAcrossReadsAndWritesUntilCredentialsChange(): void
    {
        $first = $this->createMock(SnmpClient::class);
        $first->expects($this->exactly(2))->method('get')->willReturnOnConsecutiveCalls(
            new OidList(Oid::fromInteger('1.2', 1)),
            new OidList(Oid::fromInteger('1.2', 2)),
        );
        $first->expects($this->once())->method('set');
        $second = $this->createMock(SnmpClient::class);
        $second->expects($this->once())->method('get')->willReturn(new OidList(Oid::fromInteger('1.2', 3)));
        $clients = [$first, $second];
        $client = new SnmpFreeDsxClient('unused', clientFactory: static function () use (&$clients) {
            return array_shift($clients);
        });

        $profile = ['user', 'authPriv', 'SHA', 'auth', 'AES', 'priv'];
        $this->assertSame('1', $client->getV3('.1.2', ...$profile));
        $client->setV3('.1.2', 'i', '2', ...$profile);
        $this->assertSame(['.1.2' => '2'], $client->getV3Batch(['.1.2'], ...$profile));
        $this->assertSame('3', $client->getV3('.1.2', 'user', 'authPriv', 'SHA', 'auth', 'AES', 'changed'));
    }

    public function testWriteTimeoutDiscardsTheClientBeforeTheNextRead(): void
    {
        $failed = $this->createMock(SnmpClient::class);
        $failed->expects($this->once())->method('set')->willThrowException(new ConnectionException('timeout'));
        $fresh = $this->createMock(SnmpClient::class);
        $fresh->expects($this->once())->method('get')->willReturn(new OidList(Oid::fromInteger('1.2', 2)));
        $clients = [$failed, $fresh];
        $client = new SnmpFreeDsxClient('unused', clientFactory: static function () use (&$clients) {
            return array_shift($clients);
        });

        try {
            $client->setV1('.1.2', 'i', '2', 'private');
            $this->fail('Expected a write timeout');
        } catch (PduException $e) {
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }
        $this->assertSame('2', $client->getV1('.1.2', 'private'));
    }

    public function testV1RetriesOnlyConnectionFailuresAndPreservesRequestedKeys(): void
    {
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects($this->exactly(2))->method('get')->with('.1.2', '1.3')
            ->willReturnOnConsecutiveCalls(
                $this->throwException(new ConnectionException('timeout')),
                new OidList(Oid::fromString('.1.3', ''), Oid::fromInteger('1.2', 0)),
            );
        $created = 0;
        $client = new SnmpFreeDsxClient('unused', 1200000, 1, function (array $options) use ($snmp, &$created) {
            $created++;
            $this->assertSame(1, $options['version']);
            $this->assertSame('private', $options['community']);
            $this->assertSame(2, $options['timeout_read']);
            return $snmp;
        });
        $this->assertSame(['.1.2' => '0', '1.3' => ''], $client->getV1Batch(['.1.2', '1.3'], 'private'));
        $this->assertSame(2, $created);
    }

    #[TestWith(['SHA', 'AES', 'sha1', 'aes128'])]
    #[TestWith(['md5', 'des', 'md5', 'des'])]
    #[TestWith(['SHA-256', 'AES256', 'sha256', 'aes256'])]
    public function testV3Algorithms(string $auth, string $priv, string $hash, string $cipher): void
    {
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects($this->once())->method('get')->with('.1.2')
            ->willReturn(new OidList(Oid::fromInteger('1.2', 42)));
        $factory = function (array $options) use ($hash, $cipher, $snmp) {
            $this->assertSame(3, $options['version']);
            $this->assertSame('user', $options['user']);
            $this->assertTrue($options['use_auth']);
            $this->assertTrue($options['use_priv']);
            $this->assertSame($hash, $options['auth_mech']);
            $this->assertSame($cipher, $options['priv_mech']);
            return $snmp;
        };
        $client = new SnmpFreeDsxClient('unused', clientFactory: $factory);
        $this->assertSame('42', $client->getV3('.1.2', 'user', 'authPriv', $auth, 'auth', $priv, 'priv'));
    }

    #[TestWith(['unknown', 'SHA', 'AES'])]
    #[TestWith(['authPriv', 'unknown', 'AES'])]
    #[TestWith(['authPriv', 'SHA', 'unknown'])]
    public function testInvalidSecurityOptionsAreRejected(string $level, string $auth, string $priv): void
    {
        $client = new SnmpFreeDsxClient('unused', clientFactory: fn() => $this->fail('Unexpected request'));
        $this->expectException(PduException::class);
        $this->expectExceptionMessageMatches('/Unknown SNMPv3|Unsupported FreeDSx/');
        $client->getV3('.1.2', 'user', $level, $auth, 'auth', $priv, 'priv');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testMissingOrNullBindingFails(bool $missing): void
    {
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects($this->once())->method('get')->willReturn($missing
            ? new OidList(Oid::fromInteger('1.3', 42))
            : new OidList(new Oid('1.2', null, Oid::STATUS_NO_SUCH_INSTANCE)));
        $client = new SnmpFreeDsxClient('unused', clientFactory: static fn() => $snmp);
        $this->expectException(PduException::class);
        $this->expectExceptionMessage('Missing SNMP response for OID: .1.2');
        $client->getV1('.1.2', 'public');
    }

    #[TestWith([true, 3])]
    #[TestWith([false, 1])]
    public function testReadFailureRetainsCause(bool $connectionError, int $attempts): void
    {
        $cause = $connectionError ? new ConnectionException('timeout') : new SnmpRequestException(null, 'denied');
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects($this->exactly($attempts))->method('get')->willThrowException($cause);
        $client = new SnmpFreeDsxClient('unused', retries: 2, clientFactory: static fn() => $snmp);
        try {
            $client->getV1('.1.2', 'public');
            $this->fail('Expected SNMP failure');
        } catch (PduException $e) {
            $this->assertSame($cause, $e->getPrevious());
        }
    }

    public function testUnsupportedTypeCannotSilentlyWriteAString(): void
    {
        $client = new SnmpFreeDsxClient('unused', clientFactory: fn() => $this->fail('Unexpected request'));
        $this->expectException(PduException::class);
        $this->expectExceptionMessage('Unsupported SNMP SET type');
        $client->setV1('.1.2', 'invalid', '2', 'private');
    }

    #[TestWith([1, 's', 'Server', StringValue::class])]
    #[TestWith([3, 'i', '2', IntegerValue::class])]
    public function testUnconfirmedWriteIsNotRepeated(int $version, string $type, string $value, string $class): void
    {
        $snmp = $this->createMock(SnmpClient::class);
        $snmp->expects($this->once())->method('set')->with($this->callback(
            static fn(Oid $oid) => $oid->getOid() === '.1.2'
                && $oid->getValue() instanceof $class && (string) $oid->getValue() === $value,
        ))->willThrowException(new ConnectionException('timeout'));
        $client = new SnmpFreeDsxClient('unused', clientFactory: static fn() => $snmp);
        $this->expectException(PduException::class);
        $this->expectExceptionMessage('SNMP SET failed for OID: .1.2 - timeout');
        if ($version === 1) {
            $client->setV1('.1.2', $type, $value, 'private');
        } else {
            $client->setV3('.1.2', $type, $value, 'user', 'authNoPriv', 'SHA', 'auth', '', '');
        }
    }
}
