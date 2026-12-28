<?php

declare(strict_types=1);

namespace App\Dto\Setup;

use App\Entity\Enum\SetupStep;

final readonly class SetupChecklistItem
{
    public function __construct(
        public SetupStep $step,
        public bool $done,
        public bool $skipped = false,
    ) {
    }

    /** Still to do: neither done nor skipped. */
    public function isOpen(): bool
    {
        return !$this->done && !$this->skipped;
    }
}
