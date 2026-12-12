<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Reservation;
use App\Workflow\Action\SendTemplateEmailAction;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends the online check-in invitation by hand, with the template chosen in the check-in
 * settings, to the booker: from the reservation dialog, the frontdesk and the check-in overview.
 */
final class GuestCheckInInvitationMailer
{
    public function __construct(
        private readonly GuestCheckInInvitationService $invitations,
        private readonly GuestCheckInLinkService $linkService,
        private readonly SendTemplateEmailAction $sendTemplateEmail,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Mails the invitation for this one reservation and records it in its conversations. Rooms
     * booked together each have their own check-in, so each gets its own mail. $email picks one
     * of the booker's addresses; null takes the first. Never throws: what went wrong is told in
     * the outcome.
     *
     * Checked again here, as a page may have offered the button before the stay ended: an
     * invitation goes out only while the guest can still check in, and only with a link in it.
     */
    public function send(Reservation $reservation, ?string $email = null): GuestCheckInInvitationOutcome
    {
        $blocker = $this->invitations->invitationBlocker($reservation);
        if (null !== $blocker) {
            return GuestCheckInInvitationOutcome::notSent($this->translator->trans($blocker));
        }
        // The template leaves out its link block without a link; such a mail invites to nothing.
        if (null === $this->linkService->url($reservation)) {
            return GuestCheckInInvitationOutcome::notSent($this->translator->trans('guest_checkin.tab.link_unavailable'));
        }

        try {
            $this->sendTemplateEmail->execute([
                'templateId' => $this->invitations->invitationTemplate()?->getId() ?? 0,
                'recipientType' => 'booker_email',
                'bookerEmail' => $email,
                'attachments' => [],
            ], $reservation, ['allReservations' => [$reservation]]);
        } catch (TransportExceptionInterface $e) {
            // The transport message may name the recipient, so it stays out of the log.
            $this->logger->error('Online check-in invitation could not be sent', ['reservation_id' => $reservation->getId(), 'exception' => $e::class]);

            return GuestCheckInInvitationOutcome::failed();
        } catch (\RuntimeException $e) {
            // A missing template or address (WorkflowSkippedException) and template errors all
            // carry a message meant for the user.
            return GuestCheckInInvitationOutcome::notSent($e->getMessage());
        }

        return GuestCheckInInvitationOutcome::sent();
    }
}
