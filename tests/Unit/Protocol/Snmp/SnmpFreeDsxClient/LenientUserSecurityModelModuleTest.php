<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp\SnmpFreeDsxClient;

use FreeDSx\Snmp\Exception\SecurityModelException;
use FreeDSx\Snmp\Message\AbstractMessageV3;
use FreeDSx\Snmp\Message\EngineId;
use FreeDSx\Snmp\Message\MessageHeader;
use FreeDSx\Snmp\Message\Response\MessageResponseV3;
use FreeDSx\Snmp\Message\ScopedPduResponse;
use FreeDSx\Snmp\Message\Security\UsmSecurityParameters;
use FreeDSx\Snmp\Response\ReportResponse;
use FreeDSx\Snmp\Module\SecurityModel\UserSecurityModelModule;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient\LenientUserSecurityModelModule;

class LenientUserSecurityModelModuleTest extends TestCase
{
    private bool $freeDsxAvailable;

    protected function setUp(): void
    {
        $this->freeDsxAvailable = class_exists(\FreeDSx\Snmp\SnmpClient::class);
    }

    public function testExtendsUserSecurityModelModule(): void
    {
        if (!$this->freeDsxAvailable) {
            $this->markTestSkipped('FreeDSx library not installed.');
        }

        $module = new LenientUserSecurityModelModule();

        $this->assertInstanceOf(UserSecurityModelModule::class, $module);
    }

    public function testSupportsReturnsThree(): void
    {
        if (!$this->freeDsxAvailable) {
            $this->markTestSkipped('FreeDSx library not installed.');
        }

        // USM security model is 3
        $this->assertSame(3, LenientUserSecurityModelModule::supports());
    }

    public function testHandleIncomingMessageThrowsWhenSecurityParametersMissing(): void
    {
        if (!$this->freeDsxAvailable) {
            $this->markTestSkipped('FreeDSx library not installed.');
        }

        $module = new LenientUserSecurityModelModule();

        $header = $this->createMock(MessageHeader::class);
        $message = $this->createMock(AbstractMessageV3::class);
        $message->method('getSecurityParameters')->willReturn(null);
        $message->method('getMessageHeader')->willReturn($header);

        $this->expectException(SecurityModelException::class);
        $this->expectExceptionMessage('The received SNMP message is missing the security parameters.');

        $module->handleIncomingMessage($message, [
            'use_auth' => true,
            'use_priv' => true,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, 'Authentication'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 'Privacy'])]
    public function testDataResponsesRequireRequestedProtection(bool $authenticated, string $reason): void
    {
        if (!$this->freeDsxAvailable) {
            $this->markTestSkipped('FreeDSx library not installed.');
        }

        $header = $this->createMock(MessageHeader::class);
        $header->method('hasAuthentication')->willReturn($authenticated);
        $header->method('hasPrivacy')->willReturn(false);
        $message = $this->createMock(MessageResponseV3::class);
        $message->method('getSecurityParameters')->willReturn($this->createMock(UsmSecurityParameters::class));
        $message->method('getMessageHeader')->willReturn($header);

        $this->expectException(SecurityModelException::class);
        $this->expectExceptionMessage($reason . ' was requested');
        (new LenientUserSecurityModelModule())->handleIncomingMessage($message, [
            'use_auth' => true,
            'use_priv' => true,
        ]);
    }

    public function testHandleIncomingMessagePassesThroughWhenNoAuthRequired(): void
    {
        if (!$this->freeDsxAvailable) {
            $this->markTestSkipped('FreeDSx library not installed.');
        }

        $module = new LenientUserSecurityModelModule();

        $header = $this->createMock(MessageHeader::class);
        $header->method('hasAuthentication')->willReturn(false);
        $header->method('hasPrivacy')->willReturn(false);

        $securityParams = $this->createMock(UsmSecurityParameters::class);

        $message = $this->createMock(AbstractMessageV3::class);
        $message->method('getSecurityParameters')->willReturn($securityParams);
        $message->method('getMessageHeader')->willReturn($header);

        $result = $module->handleIncomingMessage($message, [
            'use_auth' => false,
            'use_priv' => false,
        ]);

        $this->assertSame($message, $result);
    }

    public function testPlaintextReportStillRequiresAKnownEngine(): void
    {
        $header = $this->createStub(MessageHeader::class);
        $header->method('hasAuthentication')->willReturn(false);
        $header->method('hasPrivacy')->willReturn(false);
        $message = new MessageResponseV3(
            $header,
            new ScopedPduResponse($this->createStub(ReportResponse::class)),
            null,
            new UsmSecurityParameters(new EngineId('unrecognized', null)),
        );

        $this->expectException(SecurityModelException::class);
        $this->expectExceptionMessage('engine ID does not match');
        (new LenientUserSecurityModelModule())->handleIncomingMessage($message, [
            'host' => 'unused',
            'use_auth' => true,
            'use_priv' => true,
        ]);
    }
}
