<?php

declare(strict_types=1);

namespace App\Service\Setup;

use App\Dto\Setup\SetupChecklist;
use App\Dto\Setup\SetupChecklistItem;
use App\Entity\AppSettings;
use App\Entity\Enum\SetupStep;
use App\Repository\AppartmentRepository;
use App\Repository\InvoiceSettingsDataRepository;
use App\Repository\PriceRepository;
use App\Repository\ReservationOriginRepository;
use App\Repository\ReservationStatusRepository;
use App\Repository\RoomCategoryRepository;
use App\Repository\TemplateRepository;
use App\Repository\WorkflowRepository;
use App\Service\AppSettingsService;
use App\Service\InvoiceNumberGenerator;
use App\Service\MailService;
use App\Service\OnlineBooking\OnlineBookingConfigService;

/**
 * The setup checklist administrators see on the start page.
 *
 * Whether a step is done is read from the data itself, never stored: a step opens again when what
 * it asks for is gone. Only the operator's own decisions are kept, in
 * AppSettings::$setupSkippedSteps: which recommendations they skipped, and whether the setup is
 * still going on at all. Installations that are set up see nothing, unless they lack something
 * without which no reservation can be made.
 */
final readonly class SetupChecklistService
{
    public function __construct(
        private AppSettingsService $appSettings,
        private AppartmentRepository $rooms,
        private RoomCategoryRepository $categories,
        private PriceRepository $prices,
        private ReservationOriginRepository $origins,
        private ReservationStatusRepository $statuses,
        private InvoiceSettingsDataRepository $invoiceSettings,
        private TemplateRepository $templates,
        private WorkflowRepository $workflows,
        private InvoiceNumberGenerator $invoiceNumbers,
        private MailService $mail,
        private OnlineBookingConfigService $onlineBooking,
    ) {
    }

    /** The checklist to show, or null when there is nothing to set up. */
    public function getChecklist(): ?SetupChecklist
    {
        $settings = $this->appSettings->getSettings();
        $skipped = $settings->getSetupSkippedSteps();

        $hasRoom = $this->rooms->count([]) > 0;
        $hasOrigin = $this->origins->count([]) > 0;
        // The system status "canceled" is always there, but nothing to book with
        $hasStatus = [] !== $this->statuses->findDefaultIds();
        $canTakeReservations = $hasRoom && $hasOrigin && $hasStatus;

        if (null === $skipped && $canTakeReservations) {
            return null;
        }

        $categoriesWithoutPrice = $this->categories->findWithRoomsButWithoutPrice();
        $items = [
            new SetupChecklistItem(SetupStep::CATEGORY, $this->categories->count([]) > 0),
            new SetupChecklistItem(SetupStep::ROOM, $hasRoom),
            new SetupChecklistItem(SetupStep::PRICE, [] === $categoriesWithoutPrice && $this->prices->count(['type' => 2, 'active' => true]) > 0),
            new SetupChecklistItem(SetupStep::ORIGIN, $hasOrigin),
            new SetupChecklistItem(SetupStep::STATUS, $hasStatus),
        ];

        $sampleTemplates = [];
        if (null !== $skipped) {
            $sampleTemplates = $this->templates->findWithSampleAddress();
            foreach ($this->recommendations($settings, [] === $sampleTemplates) as $step => $done) {
                $items[] = new SetupChecklistItem(SetupStep::from($step), $done, !$done && \in_array($step, $skipped, true));
            }
        }

        return new SetupChecklist($items, $categoriesWithoutPrice, $sampleTemplates, null !== $skipped, $canTakeReservations);
    }

    /** Begins the guided setup of a new installation. */
    public function start(): void
    {
        $this->save([]);
    }

    /** Ends the guided setup: the checklist only comes back when reservations become impossible. */
    public function finish(): void
    {
        $this->save(null);
    }

    /** Skips a recommendation or takes it up again; without a setup going on nothing happens. */
    public function setSkipped(SetupStep $step, bool $skip): void
    {
        $skipped = $this->appSettings->getSettings()->getSetupSkippedSteps();
        if (null === $skipped || $step->isRequired()) {
            return;
        }

        $others = array_values(array_diff($skipped, [$step->value]));
        $this->save($skip ? [...$others, $step->value] : $others);
    }

    /** @return array<string, bool> step value => done */
    private function recommendations(AppSettings $settings, bool $templatesAdapted): array
    {
        $steps = [
            SetupStep::INVOICE_ISSUER->value => $this->invoiceSettings->hasUsableIssuer(),
            SetupStep::INVOICE_NUMBERS->value => $this->invoiceNumbers->hasConfiguredPattern(),
            SetupStep::TEMPLATES->value => $templatesAdapted,
        ];
        // Where the installation does not send mail at all, there is nothing to set up
        if ($this->mail->isMailEnabled()) {
            $steps[SetupStep::MAIL->value] = null !== $settings->getMailFromEmail() && '' !== trim((string) $settings->getSmtpHost());
        }
        $steps[SetupStep::WORKFLOWS->value] = $this->workflows->hasOneSwitchedOn();
        $steps[SetupStep::ONLINE_BOOKING->value] = $this->onlineBooking->getConfig()->isEnabled();

        return $steps;
    }

    /** @param list<string>|null $skipped */
    private function save(?array $skipped): void
    {
        $settings = $this->appSettings->getSettings();
        $settings->setSetupSkippedSteps($skipped);
        $this->appSettings->saveSettings($settings);
    }
}
