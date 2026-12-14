<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use DateTimeImmutable;
use Sunfox\ApcPdu\ResetStatus;

final readonly class PduTelemetry
{
    public bool $isComplete;

    /**
     * @param array<int, OutletTelemetry> $outlets
     * @param list<ReadBatchTiming> $batches
     * @param list<ReadError> $errors
     */
    public function __construct(
        public int $pduIndex,
        public ?DeviceTelemetry $device,
        public array $outlets,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
        public float $durationMs,
        public array $batches,
        public array $errors,
        public ?string $outletsEnergyStartTime,
        public ResetStatus $outletsResetStatus,
    ) {
        $this->isComplete = $errors === [];
    }
}
