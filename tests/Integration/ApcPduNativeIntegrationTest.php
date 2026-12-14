<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Integration;

use Sunfox\ApcPdu\SnmpBackend;

/**
 * Integration tests for Native SNMP client.
 *
 * @group integration
 * @group native
 */
class ApcPduNativeIntegrationTest extends AbstractSnmpIntegrationTestCase
{
    protected function backend(): SnmpBackend
    {
        return SnmpBackend::Native;
    }
}
