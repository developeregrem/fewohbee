<?php

declare(strict_types=1);

namespace App\Service\Setup;

use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Repository\ReservationOriginRepository;
use App\Repository\ReservationStatusRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates the origins and reservation statuses every installation starts with, so the first
 * reservation needs no detour through the settings.
 *
 * Idempotent: origins and statuses of the operator's own are never touched or added to.
 */
final readonly class ReservationDefaultsSeeder
{
    public function __construct(
        private EntityManagerInterface $em,
        private ReservationOriginRepository $origins,
        private ReservationStatusRepository $statuses,
        private TranslatorInterface $translator,
    ) {
    }

    public function seedDefaults(): void
    {
        if (0 === $this->origins->count([])) {
            foreach (['reservationorigin.private', 'reservationorigin.business'] as $key) {
                $origin = new ReservationOrigin();
                $origin->setName($this->translator->trans($key));
                $this->em->persist($origin);
            }
        }

        if (!$this->statuses->findOneBy(['code' => ReservationStatus::CODE_CANCELED_NOSHOW]) instanceof ReservationStatus) {
            // System status: the label comes from the translation key derived from `code`, so the
            // stored name is only a fallback and must not freeze the locale of the installation.
            $canceled = $this->status($this->translator->trans('status.canceled_noshow', locale: 'en'), '#6c757d', '#ffffff', false);
            $canceled->setCode(ReservationStatus::CODE_CANCELED_NOSHOW);
            $this->em->persist($canceled);
        }

        if ([] === $this->statuses->findDefaultIds()) {
            $this->em->persist($this->status($this->translator->trans('status.confirmed'), '#2D9434', '#ffffff', true));
            $this->em->persist($this->status($this->translator->trans('status.option'), '#f6e95c', '#000000', true));
        }

        $this->em->flush();
    }

    private function status(string $name, string $color, string $contrastColor, bool $blocking): ReservationStatus
    {
        $status = new ReservationStatus();
        $status->setName($name);
        $status->setColor($color);
        $status->setContrastColor($contrastColor);
        $status->setIsBlocking($blocking);

        return $status;
    }
}
