<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

final readonly class ReadBatch
{
    /** @param list<Field> $fields */
    public function __construct(
        public int $pduIndex,
        public string $operation,
        public array $fields,
        public ?int $outletCount = null,
        public int $bulkRows = 0,
        public ?float $deadlineMs = null,
    ) {
    }

    public function withDeadline(float $deadlineMs): self
    {
        return new self(
            $this->pduIndex,
            $this->operation,
            $this->fields,
            $this->outletCount,
            $this->bulkRows,
            $deadlineMs,
        );
    }

    /** @param list<Field> $fields */
    public function subset(array $fields): self
    {
        return new self($this->pduIndex, $this->operation, $fields, $this->outletCount);
    }
}
