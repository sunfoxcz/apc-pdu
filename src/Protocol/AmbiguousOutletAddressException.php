<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

use Sunfox\ApcPdu\InvalidResponseException;

/** @internal An ambiguous address invalidates the entire read, even in partial mode. */
final class AmbiguousOutletAddressException extends InvalidResponseException
{
}
