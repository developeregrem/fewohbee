<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Subsidiary;

/**
 * What the check-in overview lists. A search always looks through every stay, so it ignores the
 * month; the view is ALL then.
 */
final readonly class GuestCheckInOverviewFilter
{
    /** "Pending" looks this many days ahead of today. */
    public const PENDING_DAYS = 14;

    public string $search;

    /**
     * @param \DateTimeImmutable $today midnight of the current day
     * @param \DateTimeImmutable $month midnight of the first day of the month shown in ALL
     */
    public function __construct(
        public GuestCheckInOverviewView $view,
        public \DateTimeImmutable $today,
        public \DateTimeImmutable $month,
        string $search = '',
        public ?Subsidiary $subsidiary = null,
    ) {
        $this->search = trim($search);
    }

    public function isSearch(): bool
    {
        return '' !== $this->search;
    }

    /** The same filter for another view, e.g. to count the stays of a chip. */
    public function withView(GuestCheckInOverviewView $view): self
    {
        return new self($view, $this->today, $this->month, $this->search, $this->subsidiary);
    }

    /** Last day "pending" covers; arrivals up to and including it count. */
    public function pendingUntil(): \DateTimeImmutable
    {
        return $this->today->modify('+'.self::PENDING_DAYS.' days');
    }
}
