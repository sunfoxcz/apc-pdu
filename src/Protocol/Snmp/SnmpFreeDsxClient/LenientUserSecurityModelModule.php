<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp\SnmpFreeDsxClient;

use FreeDSx\Snmp\Message\AbstractMessageV3;
use FreeDSx\Snmp\Message\Response\MessageResponseV3;
use FreeDSx\Snmp\Module\SecurityModel\UserSecurityModelModule;
use FreeDSx\Snmp\Response\ReportResponse;

/**
 * Some APC devices send plaintext USM reports during time synchronization.
 * FreeDSx handles these separately from replies containing requested values.
 */
class LenientUserSecurityModelModule extends UserSecurityModelModule
{
    /** @param array<string, mixed> $options */
    public function handleIncomingMessage(AbstractMessageV3 $message, array $options): AbstractMessageV3
    {
        if (
            $message instanceof MessageResponseV3
            && $message->getScopedPdu()?->getResponse() instanceof ReportResponse
        ) {
            $header = $message->getMessageHeader();
            $options['use_auth'] = $header->hasAuthentication();
            $options['use_priv'] = $header->hasPrivacy();
        }

        return parent::handleIncomingMessage($message, $options);
    }
}
