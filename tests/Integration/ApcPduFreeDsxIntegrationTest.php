<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Integration;

use Sunfox\ApcPdu\SnmpBackend;

/**
 * Integration tests for FreeDSx SNMP client.
 *
 * @group integration
 * @group freedsx
 */
class ApcPduFreeDsxIntegrationTest extends AbstractSnmpIntegrationTestCase
{
    protected function backend(): SnmpBackend
    {
        return SnmpBackend::FreeDsx;
    }
}
