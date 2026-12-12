<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\Protocol\Snmp\Mib\Rpdu2Oid;
use Sunfox\ApcPdu\Protocol\Snmp\Mib\RpduOid;

final class MibEnumTest extends TestCase
{
    public function testPowerNet461Branches(): void
    {
        $this->assertCount(141, RpduOid::cases());
        $this->assertCount(333, Rpdu2Oid::cases());
        $this->assertSame('.1.3.6.1.4.1.318.1.1.12.1.1', RpduOid::IdentName->value);
        $this->assertSame(
            '.1.3.6.1.4.1.318.1.1.26.10.2.1.1.22',
            Rpdu2Oid::SensorTempHumidityConfigHumidityHighThresh->value
        );
    }

    public function testIndentedObjectDeclarationsAreIncluded(): void
    {
        $base = '.1.3.6.1.4.1.318.1.1.26';
        $this->assertSame($base . '.2.1.12', Rpdu2Oid::IdentLongDescription->value);
        $this->assertSame($base . '.2.1.13', Rpdu2Oid::IdentNMCSerialNumber->value);
        $this->assertSame($base . '.2.1.14', Rpdu2Oid::IndentAppBuildDate->value);
        $this->assertSame($base . '.2.1.15', Rpdu2Oid::IndentAOSBuildDate->value);
        $this->assertSame($base . '.2.1.16', Rpdu2Oid::IndentBootMonBuildDate->value);
        $this->assertSame($base . '.8.1.1.8', Rpdu2Oid::BankConfigBankPeakCurrentReset->value);
        $this->assertSame($base . '.14.1.1.8', Rpdu2Oid::AdvBankConfigBankPeakCurrentReset->value);
    }
}
