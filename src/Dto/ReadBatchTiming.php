<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use DateTimeImmutable;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\Field;

final readonly class ReadBatchTiming
{
    /**
     * @param list<Field> $requested
     * @param list<Field> $accepted
     */
    public function __construct(
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
        public float $durationMs,
        public DateTimeImmutable $measuredAt,
        public string $operation,
        public array $requested,
        public array $accepted,
        public ?PduException $failure,
        public ?int $dataRequests,
        public ?int $discoveryRequests,
    ) {
    }
}
