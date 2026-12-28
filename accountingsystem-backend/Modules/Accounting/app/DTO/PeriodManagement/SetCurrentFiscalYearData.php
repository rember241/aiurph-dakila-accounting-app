<?php

namespace Modules\Accounting\DTO\PeriodManagement;

final class SetCurrentFiscalYearData
{
    public function __construct(
        public readonly string $fiscalYearId,
        public readonly ?string $reason = null,
    )
    {
    }

    public static function fromArray(array $payload, string $id): self
    {
        return new self(fiscalYearId: $id, reason: $payload['reason'] ?? null);
    }
}
