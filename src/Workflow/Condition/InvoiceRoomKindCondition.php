<?php

declare(strict_types=1);

namespace App\Workflow\Condition;

use App\Entity\Enum\RoomCategoryKind;
use App\Entity\Invoice;
use App\Entity\Reservation;

/**
 * Matches the kind of room of the reservations an invoice was created for. An invoice can cover
 * a stay and an event at once, so it matches as soon as one of them has the selected kind, like
 * InvoiceReservationOriginCondition.
 */
class InvoiceRoomKindCondition implements WorkflowConditionInterface
{
    public function getType(): string
    {
        return 'invoice.room_kind_is';
    }

    public function getLabelKey(): string
    {
        return 'workflow.condition.invoice_room_kind_is';
    }

    public function getSupportedEntityClasses(): array
    {
        return [Invoice::class];
    }

    public function getConfigSchema(): array
    {
        return [ReservationRoomKindCondition::kindField('workflow.condition.invoice_room_kind_is')];
    }

    public function evaluate(array $config, mixed $entity, array $context): bool
    {
        if (!$entity instanceof Invoice) {
            return false;
        }

        $kind = $config['kind'] ?? null;
        $expected = is_string($kind) ? RoomCategoryKind::tryFrom($kind) : null;
        if (null === $expected) {
            return false;
        }

        foreach ($entity->getReservations() as $reservation) {
            if ($reservation instanceof Reservation && $expected === $reservation->getAppartment()?->getKind()) {
                return true;
            }
        }

        return false;
    }
}
