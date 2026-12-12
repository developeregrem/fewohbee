<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Enum\GuestCheckInStatus;
use App\Entity\MailCorrespondence;
use App\Entity\Reservation;
use App\Entity\Template;
use App\Entity\Workflow;
use App\Repository\GuestCheckInRepository;
use App\Repository\WorkflowLogRepository;
use App\Repository\WorkflowRepository;
use App\Service\PublicUrlService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * How the check-in link reaches the guest: workflows that send it, and the invitation template
 * sent by hand from the reservation dialog, the frontdesk and the check-in overview. Settings and
 * those pages use it to tell whether and when an invitation goes out.
 *
 * An invitation makes sense while the guest can still check in: the check-in is open and its
 * link can be filled in (GuestCheckInPolicy), up to the departure day. The workflow condition
 * "online check-in open" follows the same policy, so automations and the button agree.
 *
 * A workflow counts when it is enabled and sends a template that renders the link or its QR
 * code; no other configuration (trigger, conditions) is interpreted.
 */
class GuestCheckInInvitationService
{
    private const ACTION_TYPE = 'send_template_email';
    private const LINK_FUNCTIONS = ['guest_checkin_url', 'guest_checkin_qr'];

    /** @var list<Workflow>|null */
    private ?array $workflows = null;

    public function __construct(
        private readonly WorkflowRepository $workflowRepository,
        private readonly WorkflowLogRepository $logRepository,
        private readonly EntityManagerInterface $em,
        private readonly GuestCheckInConfigService $configService,
        private readonly GuestCheckInRepository $checkInRepository,
        private readonly GuestCheckInPolicy $policy,
        private readonly PublicUrlService $publicUrlService,
    ) {
    }

    /** The template sent by hand from the reservation dialog; null hides that button. */
    public function invitationTemplate(): ?Template
    {
        $template = $this->configService->getConfig()->getInvitationTemplate();

        return null !== $template && !$template->isHidden() ? $template : null;
    }

    /**
     * Why no invitation can be mailed by hand for this reservation, as a translation key; null
     * when one can.
     */
    public function invitationBlocker(Reservation $reservation): ?string
    {
        $id = (int) $reservation->getId();

        return $this->sendingBlocker()
            ?? $this->reservationBlocker($reservation, $this->checkInRepository->findStatesForReservations([$id])[$id]['status'] ?? GuestCheckInStatus::OPEN);
    }

    /**
     * The reservations of a list an invitation can be mailed by hand for (see invitationBlocker()),
     * with the settings read once for all of them.
     *
     * @param iterable<Reservation>                                           $reservations
     * @param array<int, array{status: GuestCheckInStatus, atDesk: bool}> $states       as GuestCheckInRepository::findStatesForReservations() gives them
     *
     * @return array<int, true> keyed by reservation id
     */
    public function invitableReservations(iterable $reservations, array $states): array
    {
        if (null !== $this->sendingBlocker()) {
            return [];
        }

        $invitable = [];
        foreach ($reservations as $reservation) {
            $id = (int) $reservation->getId();
            if (null === $this->reservationBlocker($reservation, $states[$id]['status'] ?? GuestCheckInStatus::OPEN)) {
                $invitable[$id] = true;
            }
        }

        return $invitable;
    }

    /** @return list<Workflow> */
    public function findInvitationWorkflows(): array
    {
        if (null !== $this->workflows) {
            return $this->workflows;
        }

        $workflows = [];
        foreach ($this->workflowRepository->findBy(['actionType' => self::ACTION_TYPE, 'isEnabled' => true], ['name' => 'ASC']) as $workflow) {
            $templateId = (int) ($workflow->getActionConfig()['templateId'] ?? 0);
            $template = $templateId > 0 ? $this->em->find(Template::class, $templateId) : null;
            if ($template instanceof Template && self::rendersLink((string) $template->getText())) {
                $workflows[] = $workflow;
            }
        }

        return $this->workflows = $workflows;
    }

    /** When the invitation last went out for this reservation, by a workflow or by hand. */
    public function lastSentAt(Reservation $reservation): ?\DateTimeImmutable
    {
        $id = $reservation->getId();

        return null === $id ? null : ($this->lastSentAtForReservations([$id])[$id] ?? null);
    }

    /**
     * lastSentAt() for a whole list, in two queries.
     *
     * @param list<int> $reservationIds
     *
     * @return array<int, \DateTimeImmutable> keyed by reservation id; never invited ones are left out
     */
    public function lastSentAtForReservations(array $reservationIds): array
    {
        if ([] === $reservationIds) {
            return [];
        }

        $workflowIds = array_values(array_filter(array_map(
            static fn (Workflow $workflow): ?int => $workflow->getId(),
            $this->findInvitationWorkflows(),
        )));
        $sentAt = $this->logRepository->findLastSuccessfulExecutionsAt($workflowIds, Reservation::class, $reservationIds);
        foreach ($this->lastSentByHandAt($reservationIds) as $id => $byHand) {
            if (!isset($sentAt[$id]) || $byHand > $sentAt[$id]) {
                $sentAt[$id] = $byHand;
            }
        }

        return $sentAt;
    }

    /**
     * When the invitation template was last mailed for each reservation, in whichever language
     * variant; read from the conversations, where every sent mail is recorded.
     *
     * @param list<int> $reservationIds
     *
     * @return array<int, \DateTimeImmutable> keyed by reservation id
     */
    private function lastSentByHandAt(array $reservationIds): array
    {
        $template = $this->invitationTemplate();
        if (null === $template) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(m.reservation) AS reservationId', 'MAX(m.created) AS created')
            ->from(MailCorrespondence::class, 'm')
            ->where('m.reservation IN (:reservations)')
            ->andWhere('m.template IN (:templates)')
            ->groupBy('m.reservation')
            ->setParameter('reservations', $reservationIds)
            ->setParameter('templates', [$template, ...$template->getVariants()])
            ->getQuery()
            ->getArrayResult();

        $sentAt = [];
        foreach ($rows as $row) {
            if (\is_string($row['created'])) {
                $sentAt[(int) $row['reservationId']] = new \DateTimeImmutable($row['created']);
            }
        }

        return $sentAt;
    }

    /** What stops every invitation by hand: no check-in, no address for its link, no template. */
    private function sendingBlocker(): ?string
    {
        return match (true) {
            !$this->configService->isEnabled() => 'guest_checkin.tab.unavailable_disabled',
            null === $this->publicUrlService->getBaseUrl() => 'guest_checkin.tab.unavailable_address',
            null === $this->invitationTemplate() => 'guest_checkin.invite.no_template',
            default => null,
        };
    }

    /** What stops the invitation for this reservation: checked in already, or no check-in possible. */
    private function reservationBlocker(Reservation $reservation, GuestCheckInStatus $status): ?string
    {
        return match (true) {
            GuestCheckInStatus::OPEN !== $status => 'guest_checkin.invite.checked_in',
            // Without a stored check-in only cancelled, past or roomless stays are not editable.
            GuestCheckInLinkState::EDITABLE !== $this->policy->linkState($reservation, null, true) => 'guest_checkin.tab.unavailable_reservation',
            default => null,
        };
    }

    private static function rendersLink(string $text): bool
    {
        foreach (self::LINK_FUNCTIONS as $function) {
            if (str_contains($text, $function)) {
                return true;
            }
        }

        return false;
    }
}
