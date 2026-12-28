<?php

declare(strict_types=1);

namespace App\Dto\Setup;

use App\Entity\RoomCategory;
use App\Entity\Template;

/** State of the setup at the time of the request, see SetupChecklistService. */
final readonly class SetupChecklist
{
    /**
     * @param list<SetupChecklistItem> $items
     * @param list<RoomCategory>       $categoriesWithoutPrice     categories with rooms, but without a room price
     * @param list<Template>           $templatesWithSampleAddress templates that still name a made-up sender
     * @param bool                     $guided                     a new installation being set up, not one that lost something it needs
     * @param bool                     $hideable                   whether the operator may put the checklist away
     */
    public function __construct(
        public array $items,
        public array $categoriesWithoutPrice,
        public array $templatesWithSampleAddress,
        public bool $guided,
        public bool $hideable,
    ) {
    }

    /** @return list<SetupChecklistItem> */
    public function getRequired(): array
    {
        return array_values(array_filter($this->items, static fn (SetupChecklistItem $item): bool => $item->step->isRequired()));
    }

    /** @return list<SetupChecklistItem> */
    public function getRecommended(): array
    {
        return array_values(array_filter($this->items, static fn (SetupChecklistItem $item): bool => !$item->step->isRequired()));
    }

    /** Steps that need no more attention: done or skipped. */
    public function countSettled(): int
    {
        return \count($this->items) - \count(array_filter($this->items, static fn (SetupChecklistItem $item): bool => $item->isOpen()));
    }

    public function isComplete(): bool
    {
        return $this->countSettled() === \count($this->items);
    }

    /** The required step to do next, null once they are all done. */
    public function getNext(): ?SetupChecklistItem
    {
        return array_find($this->getRequired(), static fn (SetupChecklistItem $item): bool => $item->isOpen());
    }
}
