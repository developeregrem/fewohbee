<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\Reservation;
use App\Event\AssistantReservationCreatedEvent;
use App\Event\CalendarImportBookingCreatedEvent;
use App\Event\GuestCheckInConfirmedEvent;
use App\Event\GuestCheckInSubmittedEvent;
use App\Event\InvoiceCreatedEvent;
use App\Event\InvoiceSentEvent;
use App\Event\InvoiceStatusChangedEvent;
use App\Event\OnlineBookingCreatedEvent;
use App\Event\ReservationConfirmationSentEvent;
use App\Event\ReservationCreatedEvent;
use App\Event\ReservationStatusChangedEvent;
use App\Workflow\Trigger\AssistantReservationCreatedTrigger;
use App\Workflow\Trigger\GuestCheckInConfirmedTrigger;
use App\Workflow\Trigger\GuestCheckInSubmittedTrigger;
use App\Workflow\Trigger\InvoiceSentTrigger;
use App\Workflow\Trigger\ReservationConfirmationSentTrigger;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens to domain events and routes them to the WorkflowEngine.
 */
class WorkflowEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly WorkflowEngine $engine,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            OnlineBookingCreatedEvent::class => 'onOnlineBookingCreated',
            CalendarImportBookingCreatedEvent::class => 'onCalendarImportBookingCreated',
            AssistantReservationCreatedEvent::class => 'onAssistantReservationCreated',
            ReservationCreatedEvent::class => 'onReservationCreated',
            ReservationStatusChangedEvent::class => 'onReservationStatusChanged',
            InvoiceCreatedEvent::class => 'onInvoiceCreated',
            InvoiceStatusChangedEvent::class => 'onInvoiceStatusChanged',
            InvoiceSentEvent::class => 'onInvoiceSent',
            GuestCheckInSubmittedEvent::class => 'onGuestCheckInSubmitted',
            GuestCheckInConfirmedEvent::class => 'onGuestCheckInConfirmed',
            ReservationConfirmationSentEvent::class => 'onReservationConfirmationSent',
        ];
    }

    public function onReservationConfirmationSent(ReservationConfirmationSentEvent $event): void
    {
        $this->engine->processEvent(ReservationConfirmationSentTrigger::TYPE, $event->reservations[0], [
            'allReservations' => $event->reservations,
        ]);
    }

    public function onOnlineBookingCreated(OnlineBookingCreatedEvent $event): void
    {
        $first = $event->reservations[0] ?? null;
        if (!$first instanceof Reservation) {
            return;
        }

        $this->engine->processEvent('online_booking.created', $first, [
            'booker' => $event->booker,
            'allReservations' => $event->reservations,
        ]);
    }

    public function onCalendarImportBookingCreated(CalendarImportBookingCreatedEvent $event): void
    {
        $this->engine->processEvent('calendar_import.created', $event->reservation);
    }

    public function onAssistantReservationCreated(AssistantReservationCreatedEvent $event): void
    {
        $this->engine->processEvent(AssistantReservationCreatedTrigger::TYPE, $event->reservation, [
            'booker' => $event->booker,
        ]);
    }

    public function onReservationCreated(ReservationCreatedEvent $event): void
    {
        $first = $event->reservations[0] ?? null;
        if (!$first instanceof Reservation) {
            return;
        }

        $this->engine->processEvent('reservation.created', $first, [
            'allReservations' => $event->reservations,
        ]);
    }

    public function onReservationStatusChanged(ReservationStatusChangedEvent $event): void
    {
        $this->engine->processEvent('reservation.status_changed', $event->reservation, [
            'previousStatus' => $event->previousStatus,
        ]);
    }

    public function onInvoiceCreated(InvoiceCreatedEvent $event): void
    {
        $this->engine->processEvent('invoice.created', $event->invoice);
    }

    public function onInvoiceSent(InvoiceSentEvent $event): void
    {
        $this->engine->processEvent(InvoiceSentTrigger::TYPE, $event->invoice);
    }

    public function onGuestCheckInSubmitted(GuestCheckInSubmittedEvent $event): void
    {
        $this->engine->processEvent(GuestCheckInSubmittedTrigger::TYPE, $event->reservation);
    }

    public function onGuestCheckInConfirmed(GuestCheckInConfirmedEvent $event): void
    {
        $this->engine->processEvent(GuestCheckInConfirmedTrigger::TYPE, $event->reservation);
    }

    public function onInvoiceStatusChanged(InvoiceStatusChangedEvent $event): void
    {
        $this->engine->processEvent('invoice.status_changed', $event->invoice, [
            'previousStatus' => $event->previousStatus,
        ]);
    }
}
