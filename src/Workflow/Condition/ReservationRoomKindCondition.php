<?php

declare(strict_types=1);

namespace App\Workflow\Condition;

use App\Entity\Enum\RoomCategoryKind;
use App\Entity\Reservation;

/**
 * Matches the kind of room booked (RoomCategoryKind of its category): accommodation or event
 * space, e.g. to send a guest mail for overnight stays only.
 */
class ReservationRoomKindCondition implements WorkflowConditionInterface
{
    public function getType(): string
    {
        return 'reservation.room_kind_is';
    }

    public function getLabelKey(): string
    {
        return 'workflow.condition.reservation_room_kind_is';
    }

    public function getSupportedEntityClasses(): array
    {
        return [Reservation::class];
    }

    public function getConfigSchema(): array
    {
        return [self::kindField('workflow.condition.reservation_room_kind_is')];
    }

    public function evaluate(array $config, mixed $entity, array $context): bool
    {
        if (!$entity instanceof Reservation) {
            return false;
        }

        $kind = $config['kind'] ?? null;
        $expected = is_string($kind) ? RoomCategoryKind::tryFrom($kind) : null;

        return null !== $expected && $expected === $entity->getAppartment()?->getKind();
    }

    /**
     * The select of the room kinds, shared with InvoiceRoomKindCondition.
     *
     * @return array<string, mixed>
     */
    public static function kindField(string $label): array
    {
        return [
            'key' => 'kind',
            'type' => 'select',
            'label' => $label,
            'default' => RoomCategoryKind::ACCOMMODATION->value,
            'options' => array_map(
                static fn (RoomCategoryKind $kind): array => ['value' => $kind->value, 'label' => $kind->labelKey()],
                RoomCategoryKind::cases(),
            ),
        ];
    }
}
