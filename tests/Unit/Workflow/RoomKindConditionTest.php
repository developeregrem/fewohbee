<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workflow;

use App\Entity\Appartment;
use App\Entity\Enum\RoomCategoryKind;
use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\RoomCategory;
use App\Workflow\Condition\InvoiceRoomKindCondition;
use App\Workflow\Condition\ReservationRoomKindCondition;
use PHPUnit\Framework\TestCase;

final class RoomKindConditionTest extends TestCase
{
    public function testAStayInARoomIsAccommodation(): void
    {
        $condition = new ReservationRoomKindCondition();
        $stay = $this->reservationIn(RoomCategoryKind::ACCOMMODATION);

        self::assertTrue($condition->evaluate(['kind' => 'accommodation'], $stay, []));
        self::assertFalse($condition->evaluate(['kind' => 'event_space'], $stay, []));
    }

    public function testABookingOfAnEventSpaceIsNoAccommodation(): void
    {
        $condition = new ReservationRoomKindCondition();
        $event = $this->reservationIn(RoomCategoryKind::EVENT_SPACE);

        self::assertTrue($condition->evaluate(['kind' => 'event_space'], $event, []));
        self::assertFalse($condition->evaluate(['kind' => 'accommodation'], $event, []));
    }

    public function testARoomWithoutCategoryCountsAsAccommodation(): void
    {
        $reservation = new Reservation();
        $reservation->setAppartment(new Appartment());

        self::assertTrue((new ReservationRoomKindCondition())->evaluate(['kind' => 'accommodation'], $reservation, []));
    }

    public function testAMissingOrUnknownKindMatchesNothing(): void
    {
        $condition = new ReservationRoomKindCondition();
        $stay = $this->reservationIn(RoomCategoryKind::ACCOMMODATION);

        self::assertFalse($condition->evaluate([], $stay, []));
        self::assertFalse($condition->evaluate(['kind' => 'castle'], $stay, []));
        self::assertFalse($condition->evaluate(['kind' => ['accommodation']], $stay, []));
        self::assertFalse($condition->evaluate(['kind' => 'accommodation'], new Reservation(), []), 'No room, no kind');
        self::assertFalse($condition->evaluate(['kind' => 'accommodation'], new Invoice(), []));
    }

    public function testAnInvoiceMatchesWhenOneOfItsReservationsHasTheKind(): void
    {
        $condition = new InvoiceRoomKindCondition();
        $mixed = $this->invoiceFor(RoomCategoryKind::ACCOMMODATION, RoomCategoryKind::EVENT_SPACE);
        $eventOnly = $this->invoiceFor(RoomCategoryKind::EVENT_SPACE);

        self::assertTrue($condition->evaluate(['kind' => 'accommodation'], $mixed, []));
        self::assertTrue($condition->evaluate(['kind' => 'event_space'], $mixed, []));
        self::assertFalse($condition->evaluate(['kind' => 'accommodation'], $eventOnly, []));
        self::assertFalse($condition->evaluate(['kind' => 'accommodation'], $this->invoiceFor(), []), 'Without reservations');
        self::assertFalse($condition->evaluate(['kind' => 'event_space'], $this->reservationIn(RoomCategoryKind::EVENT_SPACE), []));
    }

    public function testBothOfferTheKindsAsSelect(): void
    {
        foreach ([new ReservationRoomKindCondition(), new InvoiceRoomKindCondition()] as $condition) {
            $field = $condition->getConfigSchema()[0];

            self::assertSame('kind', $field['key']);
            self::assertSame('select', $field['type']);
            self::assertSame('accommodation', $field['default']);
            self::assertSame(
                [['value' => 'accommodation', 'label' => 'category.kind.accommodation'], ['value' => 'event_space', 'label' => 'category.kind.event_space']],
                $field['options'],
            );
        }
    }

    private function reservationIn(RoomCategoryKind $kind): Reservation
    {
        $category = new RoomCategory();
        $category->setKind($kind);
        $room = new Appartment();
        $room->setRoomCategory($category);
        $reservation = new Reservation();
        $reservation->setAppartment($room);

        return $reservation;
    }

    private function invoiceFor(RoomCategoryKind ...$kinds): Invoice
    {
        $invoice = new Invoice();
        foreach ($kinds as $kind) {
            $invoice->addReservation($this->reservationIn($kind));
        }

        return $invoice;
    }
}
