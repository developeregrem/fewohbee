<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\ReservationStatus;
use App\Entity\Workflow;
use App\Repository\WorkflowRepository;
use App\Workflow\Trigger\AssistantReservationCreatedTrigger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates or updates system workflows and example workflows.
 *
 * Idempotent: name and description are always updated to reflect current
 * translations. The is_enabled flag is only set on initial creation so that
 * user-changed toggle states are preserved on subsequent runs.
 */
class WorkflowSeeder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WorkflowRepository $workflowRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function seedInternalWorkflows(): void
    {
        $this->createOrUpdate(
            systemCode: 'confirm_online_booking',
            name: 'workflow.system.confirm_online_booking.name',
            description: 'workflow.system.confirm_online_booking.description',
            triggerType: 'online_booking.created',
            actionType: 'send_template_email',
            defaultEnabled: false,
            conditions: [['type' => 'reservation.has_booker_email', 'config' => []]],
            actionConfig: [
                'recipientType' => 'booker_email',
                'templateId' => 0,
                'customRecipient' => '',
                'attachments' => [],
                'attachmentPolicy' => 'skip_missing',
            ],
            isSystem: true,
        );

        $this->createOrUpdate(
            systemCode: 'notify_online_booking',
            name: 'workflow.system.notify_online_booking.name',
            description: 'workflow.system.notify_online_booking.description',
            triggerType: 'online_booking.created',
            actionType: 'send_notification_email',
            defaultEnabled: true,
            isSystem: true,
        );

        $this->createOrUpdate(
            systemCode: 'notify_calendar_import',
            name: 'workflow.system.notify_calendar_import.name',
            description: 'workflow.system.notify_calendar_import.description',
            triggerType: 'calendar_import.created',
            actionType: 'send_notification_email',
            defaultEnabled: true,
            isSystem: true,
        );

        $this->em->flush();
    }

    /**
     * Seeds the system workflows of the AI assistant (MCP) feature. Called when an administrator
     * switches MCP on, not by a migration: installations that never use MCP should not see them.
     * Idempotent; re-enabling MCP neither duplicates the workflow nor re-enables it.
     */
    public function seedAssistantWorkflows(): void
    {
        $this->createOrUpdate(
            systemCode: 'notify_assistant_booking',
            name: 'workflow.system.notify_assistant_booking.name',
            description: 'workflow.system.notify_assistant_booking.description',
            triggerType: AssistantReservationCreatedTrigger::TYPE,
            actionType: 'create_in_app_notification',
            defaultEnabled: true,
            actionConfig: [
                'severity' => 'info',
                'requiredRole' => '',
                'note' => $this->translator->trans('workflow.system.notify_assistant_booking.note'),
            ],
            isSystem: true,
        );

        $this->em->flush();
    }

    /**
     * Seeds the invitation example of the online check-in. Called when an administrator switches
     * the check-in on, so installations that never use it do not see it. Idempotent; switching it
     * on again neither duplicates the workflow nor re-enables it.
     *
     * Submissions waiting for review need no workflow: GuestCheckInReviewProvider lists them in
     * the notification centre until they are confirmed or discarded.
     */
    public function seedGuestCheckInWorkflows(): void
    {
        $this->createOrUpdate(
            systemCode: 'example_guest_checkin_invitation',
            name: 'workflow.system.example_guest_checkin_invitation.name',
            description: 'workflow.system.example_guest_checkin_invitation.description',
            triggerType: 'reservation.days_before_start',
            actionType: 'send_template_email',
            defaultEnabled: false,
            conditions: [
                ['type' => 'reservation.has_booker_email', 'config' => []],
                ['type' => 'reservation.guest_checkin', 'config' => ['state' => 'open']],
            ],
            triggerConfig: ['days' => 7, 'runOnDays' => 'daily', 'runAtHour' => 10],
            actionConfig: ['recipientType' => 'booker_email', 'templateId' => 0, 'customRecipient' => ''],
            isSystem: false,
        );

        $this->em->flush();
    }

    /**
     * Seeds the examples that come with the sample data. Expects the sample reservation statuses
     * to be stored already, because the booking confirmation refers to one of them.
     */
    public function seedExampleWorkflows(): void
    {
        $confirmationConditions = [['type' => 'reservation.has_booker_email', 'config' => []]];
        // Options get no confirmation, and with a delay a booking cancelled meanwhile gets none either.
        $confirmedStatusId = $this->findConfirmedStatusId();
        if (null !== $confirmedStatusId) {
            $confirmationConditions[] = ['type' => 'reservation.status_is', 'config' => ['statusId' => $confirmedStatusId]];
        }

        $this->createOrUpdate(
            systemCode: 'example_booking_confirmation',
            name: 'workflow.system.example_booking_confirmation.name',
            description: 'workflow.system.example_booking_confirmation.description',
            triggerType: 'reservation.created',
            actionType: 'send_template_email',
            defaultEnabled: false,
            conditions: $confirmationConditions,
            actionConfig: ['recipientType' => 'booker_email', 'templateId' => 0, 'customRecipient' => ''],
            isSystem: false,
        );

        $this->createOrUpdate(
            systemCode: 'example_arrival_reminder',
            name: 'workflow.system.example_arrival_reminder.name',
            description: 'workflow.system.example_arrival_reminder.description',
            triggerType: 'reservation.days_before_start',
            actionType: 'send_template_email',
            defaultEnabled: false,
            conditions: [['type' => 'reservation.has_booker_email', 'config' => []]],
            // Every day, but at 09:00 rather than right after midnight.
            triggerConfig: ['days' => 3, 'runOnDays' => 'daily', 'runAtHour' => 9],
            actionConfig: ['recipientType' => 'booker_email', 'templateId' => 0, 'customRecipient' => ''],
            isSystem: false,
        );

        $this->createOrUpdate(
            systemCode: 'example_invoice_reminder',
            name: 'workflow.system.example_invoice_reminder.name',
            description: 'workflow.system.example_invoice_reminder.description',
            triggerType: 'invoice.days_after_date',
            actionType: 'send_template_email',
            defaultEnabled: false,
            conditions: [['type' => 'invoice.has_email', 'config' => []]],
            // A payment reminder is a working-day mail: Sunday's due dates go out on Monday.
            triggerConfig: ['days' => 14, 'runOnDays' => 'mon_fri', 'runAtHour' => 9],
            actionConfig: ['recipientType' => 'invoice_email', 'templateId' => 0, 'customRecipient' => ''],
            isSystem: false,
        );

        $this->createOrUpdate(
            systemCode: 'example_send_invoice_email',
            name: 'workflow.system.example_send_invoice_email.name',
            description: 'workflow.system.example_send_invoice_email.description',
            triggerType: 'invoice.created',
            actionType: 'send_invoice_email',
            defaultEnabled: false,
            conditions: [['type' => 'invoice.has_email', 'config' => []]],
            actionConfig: ['recipientType' => 'invoice_email', 'templateId' => 0, 'customRecipient' => '', 'attachmentMode' => 'einvoice_preferred', 'attachXml' => 'no'],
            isSystem: false,
        );

        $this->createOrUpdate(
            systemCode: 'example_invoice_paid_reservation_status',
            name: 'workflow.system.example_invoice_paid_reservation_status.name',
            description: 'workflow.system.example_invoice_paid_reservation_status.description',
            triggerType: 'invoice.status_changed',
            actionType: 'change_reservation_status',
            defaultEnabled: false,
            conditions: [['type' => 'invoice.status_is', 'config' => ['status' => 2]]],
            actionConfig: ['statusId' => 0],
            isSystem: false,
        );

        $this->em->flush();
    }

    /**
     * "Confirmed" is an ordinary status without a code. The sample data stores it under its
     * translated name, so that name is the only way to recognise it.
     */
    private function findConfirmedStatusId(): ?int
    {
        return $this->em->getRepository(ReservationStatus::class)
            ->findOneBy(['name' => $this->translator->trans('status.confirmed')])
            ?->getId();
    }

    /**
     * Create a system workflow if it does not exist yet, or update its name/description
     * if it already exists. The is_enabled flag is only set on initial creation.
     *
     * @param list<array{type: string, config: array<string, mixed>}> $conditions
     * @param array<string, mixed>                                    $actionConfig
     * @param array<string, mixed>                                    $triggerConfig
     */
    private function createOrUpdate(
        string $systemCode,
        string $name,
        string $description,
        string $triggerType,
        string $actionType,
        bool $defaultEnabled = true,
        array $conditions = [],
        array $actionConfig = [],
        array $triggerConfig = [],
        bool $isSystem = true,
    ): void {
        $existing = $this->workflowRepository->findBySystemCode($systemCode);

        if ($existing instanceof Workflow) {
            // Only update translatable fields; never touch is_enabled (user may have changed it)
            $existing->setName($name);
            $existing->setDescription($description);

            return;
        }

        $workflow = new Workflow();
        $workflow->setName($this->translator->trans($name));
        $workflow->setDescription($this->translator->trans($description));
        $workflow->setIsSystem($isSystem);
        $workflow->setSystemCode($systemCode);
        $workflow->setTriggerType($triggerType);
        $workflow->setTriggerConfig($triggerConfig);
        $workflow->setConditions($conditions);
        $workflow->setActionType($actionType);
        $workflow->setActionConfig($actionConfig);
        $workflow->setIsEnabled($defaultEnabled);

        $this->em->persist($workflow);
    }
}
