<?php

declare(strict_types=1);

namespace App\Workflow\Action;

use App\Entity\Reservation;
use App\Service\AppSettingsService;
use App\Service\MailService;
use App\Service\PublicUrlService;
use App\Workflow\WorkflowSkippedException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sends a lightweight notification email to the hotelier.
 *
 * This action replaces the former BookingNotificationService and is used
 * by internal (system) workflows for online-booking and calendar-import
 * notifications. The email body is built from translation keys, not from
 * user-defined templates.
 */
class SendNotificationEmailAction implements WorkflowActionInterface
{
    public function __construct(
        private readonly AppSettingsService $settingsService,
        private readonly MailService $mailService,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly PublicUrlService $publicUrlService,
    ) {
    }

    public function getType(): string
    {
        return 'send_notification_email';
    }

    public function getLabelKey(): string
    {
        return 'workflow.action.send_notification_email';
    }

    public function getSupportedEntityClasses(): array
    {
        return [Reservation::class];
    }

    public function getSupportedTriggerTypes(): array
    {
        return ['online_booking.created', 'calendar_import.created'];
    }

    public function getConfigSchema(): array
    {
        return [];
    }

    public function execute(array $config, mixed $entity, array $context): string
    {
        $to = $this->settingsService->getNotificationEmail();
        if (null === $to || '' === $to) {
            throw new WorkflowSkippedException($this->translator->trans('workflow.log.skipped_no_notification_email'));
        }

        $allReservations = $context['allReservations'] ?? null;

        if (is_array($allReservations) && count($allReservations) > 0) {
            return $this->sendOnlineBookingNotification($to, $allReservations);
        }

        if ($entity instanceof Reservation) {
            if (null !== $entity->getCalendarSyncImport()) {
                return $this->sendCalendarImportNotification($to, $entity);
            }

            return $this->sendOnlineBookingNotification($to, [$entity]);
        }

        throw new WorkflowSkippedException($this->translator->trans('workflow.log.skipped_unsupported_entity'));
    }

    /** @param Reservation[] $reservations */
    private function sendOnlineBookingNotification(string $to, array $reservations): string
    {
        $subject = $this->subject('app_settings.notification_mail.online_booking_subject', $reservations[0], $this->bookerName($reservations[0]));
        $body = $this->buildOnlineBookingBody($reservations);
        $this->mailService->sendHTMLMail($to, $subject, $body);

        return $this->translator->trans('workflow.log.notification_online_booking_sent', ['%recipient%' => $to, '%count%' => count($reservations)]);
    }

    private function sendCalendarImportNotification(string $to, Reservation $reservation): string
    {
        $subject = $this->subject('app_settings.notification_mail.calendar_import_subject', $reservation, (string) $reservation->getCalendarSyncImport()?->getName());
        $body = $this->buildCalendarImportBody($reservation);
        $this->mailService->sendHTMLMail($to, $subject, $body);

        return $this->translator->trans('workflow.log.notification_calendar_import_sent', ['%recipient%' => $to]);
    }

    /** @param Reservation[] $reservations */
    private function buildOnlineBookingBody(array $reservations): string
    {
        $greeting = $this->translator->trans('app_settings.notification_mail.greeting');
        $intro = $this->translator->trans('app_settings.notification_mail.online_booking_intro');

        $rows = '';
        foreach ($reservations as $reservation) {
            $rows .= $this->buildReservationRow($reservation);
        }

        $bookerInfo = '';
        $first = $reservations[0] ?? null;
        if ($first instanceof Reservation && null !== $first->getBooker()) {
            $bookerLabel = $this->translator->trans('app_settings.notification_mail.booker');
            $bookerName = $this->bookerName($first);
            $bookerInfo = "<p><strong>{$bookerLabel}:</strong> {$this->esc($bookerName)}</p>";
        }

        return <<<HTML
            <p>{$greeting}</p>
            <p>{$intro}</p>
            {$rows}
            {$bookerInfo}
            {$this->buildFooter()}
            HTML;
    }

    private function buildCalendarImportBody(Reservation $reservation): string
    {
        $greeting = $this->translator->trans('app_settings.notification_mail.greeting');
        $intro = $this->translator->trans('app_settings.notification_mail.calendar_import_intro');

        $row = $this->buildReservationRow($reservation);

        $originInfo = '';
        if (null !== $reservation->getCalendarSyncImport()) {
            $originLabel = $this->translator->trans('app_settings.notification_mail.origin');
            $originName = $reservation->getCalendarSyncImport()->getName();
            $originInfo = "<p><strong>{$originLabel}:</strong> {$this->esc($originName)}</p>";
        }

        return <<<HTML
            <p>{$greeting}</p>
            <p>{$intro}</p>
            {$row}
            {$originInfo}
            {$this->buildFooter()}
            HTML;
    }

    private function buildReservationRow(Reservation $reservation): string
    {
        $roomLabel = $this->translator->trans('app_settings.notification_mail.room');
        $periodLabel = $this->translator->trans('app_settings.notification_mail.period');
        $guestsLabel = $this->translator->trans('app_settings.notification_mail.guests');

        $room = $reservation->getAppartment() ? $this->esc((string) $reservation->getAppartment()->getNumber()) : '–';
        $from = $this->date($reservation->getStartDate());
        $to = $this->date($reservation->getVisibleEndDate());
        $persons = $reservation->getPersons();
        $url = $this->appUrl('start', ['reservation' => $reservation->getId()]);
        $linkText = $this->translator->trans('app_settings.notification_mail.open_reservation');

        return <<<HTML
            <table style="border-collapse:collapse;margin-bottom:8px">
                <tr><td style="padding:2px 8px 2px 0;font-weight:bold">{$roomLabel}:</td><td>{$room}</td></tr>
                <tr><td style="padding:2px 8px 2px 0;font-weight:bold">{$periodLabel}:</td><td>{$from} – {$to}</td></tr>
                <tr><td style="padding:2px 8px 2px 0;font-weight:bold">{$guestsLabel}:</td><td>{$persons}</td></tr>
                <tr><td colspan="2" style="padding:2px 0"><a href="{$this->esc($url)}">{$linkText}</a></td></tr>
            </table>
            HTML;
    }

    /** What, who and when, so that the messages can be told apart in the inbox: "New online booking: Max Mustermann, 12.01.2030 – 14.01.2030" */
    private function subject(string $labelKey, Reservation $reservation, string $name): string
    {
        return $this->translator->trans('app_settings.notification_mail.'.('' === $name ? 'subject' : 'subject_with_name'), [
            '%label%' => $this->translator->trans($labelKey),
            '%name%' => $name,
            '%from%' => $this->date($reservation->getStartDate()),
            '%to%' => $this->date($reservation->getVisibleEndDate()),
        ]);
    }

    /** The day as the language of the mail writes it: "12.01.2030", "Jan 12, 2030" */
    private function date(\DateTimeInterface $date): string
    {
        // Only the calendar day matters: in UTC no timezone can shift it
        $day = new \DateTimeImmutable($date->format('Y-m-d'), new \DateTimeZone('UTC'));
        $formatter = new \IntlDateFormatter($this->translator->getLocale(), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, 'UTC');

        return $formatter->format($day) ?: $day->format('Y-m-d');
    }

    private function bookerName(Reservation $reservation): string
    {
        $booker = $reservation->getBooker();

        return null === $booker ? '' : trim($booker->getFirstname().' '.$booker->getLastname());
    }

    /**
     * The calendar import sends its mail from cron, where the router does not know the address of
     * the app: the public address comes first, without one what the router knows (the address of
     * the current request, in cron DEFAULT_URI).
     *
     * @param array<string, mixed> $parameters
     */
    private function appUrl(string $route, array $parameters = []): string
    {
        return $this->publicUrlService->generate($route, $parameters)
            ?? $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function buildFooter(): string
    {
        $url = $this->appUrl('dashboard.redirect');
        $linkText = $this->translator->trans('app_settings.notification_mail.open_app');
        $footer = $this->translator->trans('app_settings.notification_mail.footer');

        return <<<HTML
            <p><a href="{$this->esc($url)}">{$linkText}</a></p>
            <hr>
            <p style="color:#888;font-size:12px">{$footer}</p>
            HTML;
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
