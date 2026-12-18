<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\Template;
use App\Entity\Workflow;
use App\Entity\WorkflowPendingRun;
use App\Repository\AccountingAccountRepository;
use App\Repository\TaxRateRepository;
use App\Repository\WorkflowLogRepository;
use App\Repository\WorkflowRepository;
use App\Service\AppSettingsService;
use App\Service\BookingJournal\AccountingSettingsService;
use App\Service\DisplayNameResolver;
use App\Workflow\Action\WorkflowActionRegistry;
use App\Workflow\Attachment\WorkflowAttachmentResolver;
use App\Workflow\Condition\WorkflowConditionRegistry;
use App\Workflow\Trigger\WorkflowTriggerGroup;
use App\Workflow\Trigger\WorkflowTriggerRegistry;
use App\Workflow\WorkflowDelay;
use App\Workflow\WorkflowPendingRunService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/settings/workflows')]
#[IsGranted('ROLE_ADMIN')]
class WorkflowController extends AbstractController
{
    public function __construct(
        private readonly WorkflowRepository $workflowRepository,
        private readonly WorkflowTriggerRegistry $triggerRegistry,
        private readonly WorkflowConditionRegistry $conditionRegistry,
        private readonly WorkflowActionRegistry $actionRegistry,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly AppSettingsService $settingsService,
        private readonly AccountingSettingsService $accountingSettingsService,
        private readonly AccountingAccountRepository $accountRepo,
        private readonly TaxRateRepository $taxRateRepo,
        private readonly DisplayNameResolver $displayNameResolver,
    ) {
    }

    #[Route('', name: 'settings.workflows.index', methods: ['GET'])]
    public function index(): Response
    {
        // Grouped by what they react to (the trigger's group), in the order of the groups; within
        // a group the built-in workflows come first, then the own ones by name. Empty groups drop.
        $groups = [];
        foreach (WorkflowTriggerGroup::cases() as $group) {
            $groups[$group->value] = ['group' => $group, 'workflows' => []];
        }
        $workflows = [...$this->workflowRepository->findSystemWorkflows(), ...$this->workflowRepository->findUserWorkflows()];
        foreach ($workflows as $workflow) {
            $groups[$this->triggerRegistry->groupOf($workflow->getTriggerType())->value]['workflows'][] = $workflow;
        }

        return $this->render('Settings/Workflow/index.html.twig', [
            'groups' => array_values(array_filter($groups, static fn (array $entry): bool => [] !== $entry['workflows'])),
        ]);
    }

    #[Route('/new', name: 'settings.workflows.new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $workflow = new Workflow();

        return $this->handleForm($request, $workflow, true);
    }

    #[Route('/{id}/edit', name: 'settings.workflows.edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Workflow $workflow): Response
    {
        return $this->handleForm($request, $workflow, false);
    }

    #[Route('/{id}/toggle', name: 'settings.workflows.toggle', methods: ['POST'])]
    public function toggle(Request $request, Workflow $workflow): JsonResponse
    {
        if (!$this->isCsrfTokenValid('workflow-toggle-'.$workflow->getId(), $request->request->get('_token'))) {
            return new JsonResponse(['error' => 'Invalid CSRF token'], 403);
        }

        $workflow->setIsEnabled(!$workflow->isEnabled());
        $this->em->flush();

        return new JsonResponse([
            'enabled' => $workflow->isEnabled(),
        ]);
    }

    #[Route('/{id}/delete', name: 'settings.workflows.delete', methods: ['DELETE'])]
    public function delete(Request $request, Workflow $workflow): Response
    {
        if ($workflow->isSystem()) {
            $this->addFlash('danger', 'workflow.flash.cannot_delete_system');

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        if ($this->isCsrfTokenValid('delete'.$workflow->getId(), $request->request->get('_token'))) {
            $this->em->remove($workflow);
            $this->em->flush();
            $this->addFlash('success', 'workflow.flash.deleted');
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/logs', name: 'settings.workflows.logs', methods: ['GET'])]
    public function logs(Request $request, Workflow $workflow, WorkflowLogRepository $logRepository, WorkflowPendingRunService $pendingRuns): Response
    {
        $perPage = 25;
        $page = max(1, (int) $request->query->get('page', 1));
        $total = $logRepository->countByWorkflow($workflow->getId());
        $pages = $total > 0 ? (int) ceil($total / $perPage) : 1;
        $page = min($page, $pages);

        return $this->render('Settings/Workflow/_log_table.html.twig', [
            'logs' => $logRepository->findRecentByWorkflow($workflow->getId(), $page, $perPage),
            // Runs still waiting for their delay, above the log on its first page
            'pendingRuns' => 1 === $page ? $pendingRuns->pendingOf($workflow) : [],
            'workflow' => $workflow,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    /** A delayed run is dropped before it is due; the log notes who did it. */
    #[Route('/pending/{id}', name: 'settings.workflows.pending.cancel', methods: ['DELETE'])]
    public function cancelPendingRun(Request $request, WorkflowPendingRun $run, WorkflowPendingRunService $pendingRuns): Response
    {
        if (!$this->isCsrfTokenValid('delete'.'workflow-pending-'.$run->getId(), (string) $request->request->get('_token'))) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }
        $pendingRuns->cancel($run);

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route('/preview', name: 'settings.workflows.preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $triggerType = $request->request->get('triggerType', '');

        if (!$this->triggerRegistry->has($triggerType)) {
            return new JsonResponse(['entities' => [], 'total' => 0]);
        }

        $trigger = $this->triggerRegistry->get($triggerType);
        $triggerConfigRaw = $request->request->get('triggerConfig', '{}');
        $triggerConfig = json_decode($triggerConfigRaw, true) ?: [];
        $conditions = json_decode($request->request->get('conditions', '[]'), true) ?: [];

        $entities = $trigger->findPreviewEntities($this->em, $triggerConfig, 20);

        // Apply all condition filters (AND)
        foreach ($conditions as $conditionDef) {
            $condType = $conditionDef['type'] ?? '';
            if ($condType && $this->conditionRegistry->has($condType)) {
                $condition = $this->conditionRegistry->get($condType);
                $condConfig = $conditionDef['config'] ?? [];
                $entities = array_filter(
                    $entities,
                    fn ($entity) => $condition->evaluate($condConfig, $entity, [])
                );
            }
        }

        $results = [];
        foreach ($entities as $entity) {
            $results[] = $this->serializePreviewEntity($entity);
        }

        return new JsonResponse([
            'entities' => $results,
            'total' => count($results),
        ]);
    }

    #[Route('/compatible-options', name: 'settings.workflows.compatible_options', methods: ['POST'])]
    public function compatibleOptions(Request $request): JsonResponse
    {
        $triggerType = $request->request->get('triggerType', '');

        if (!$this->triggerRegistry->has($triggerType)) {
            return new JsonResponse(['conditions' => [], 'actions' => []]);
        }

        $trigger = $this->triggerRegistry->get($triggerType);
        $entityClass = $trigger->getEntityClass();

        $conditions = [['type' => '', 'label' => $this->translator->trans('workflow.form.no_condition')]];
        if ($entityClass) {
            foreach ($this->conditionRegistry->getForEntityClass($entityClass) as $condition) {
                $conditions[] = [
                    'type' => $condition->getType(),
                    'label' => $this->translator->trans($condition->getLabelKey()),
                    'configSchema' => $this->enrichAndTranslateSchema($condition->getConfigSchema(), $entityClass),
                ];
            }
        }

        $actions = [];
        foreach ($this->actionRegistry->getForEntityClass($entityClass ?: null) as $action) {
            $supportedTriggers = $action->getSupportedTriggerTypes();
            if (!empty($supportedTriggers) && !in_array($triggerType, $supportedTriggers, true)) {
                continue;
            }
            $actions[] = [
                'type' => $action->getType(),
                'label' => $this->translator->trans($action->getLabelKey()),
                'configSchema' => $this->enrichAndTranslateSchema($action->getConfigSchema(), $entityClass ?? ''),
            ];
        }

        return new JsonResponse([
            'conditions' => $conditions,
            'actions' => $actions,
            // An event-driven trigger can wait before its workflow runs (WorkflowDelay)
            'triggerConfigSchema' => $this->enrichAndTranslateSchema(
                $trigger->isEventDriven() ? [...$trigger->getConfigSchema(), ...WorkflowDelay::configSchema()] : $trigger->getConfigSchema(),
                $entityClass ?? '',
            ),
        ]);
    }

    /**
     * Translate label keys in a config schema and resolve template_select fields.
     *
     * @param array<int, array<string, mixed>> $schema
     *
     * @return array<int, array<string, mixed>>
     */
    private function enrichAndTranslateSchema(array $schema, string $entityClass): array
    {
        $result = [];
        foreach ($schema as $field) {
            $type = $field['type'] ?? '';

            if ('template_select' === $type) {
                $templateTypes = $field['templateTypes'] ?? [];
                $field['type'] = 'select';
                $field['options'] = $this->loadTemplateOptions($templateTypes, $entityClass);
                unset($field['templateTypes']);
            } elseif ('reservation_status_select' === $type) {
                $field['type'] = 'select';
                $field['options'] = $this->loadReservationStatusOptions();
            } elseif ('reservation_origin_select' === $type) {
                $field['type'] = 'select';
                $field['options'] = $this->loadReservationOriginOptions();
            } elseif ('accounting_account_select' === $type) {
                $field['type'] = 'select';
                $field['options'] = $this->loadAccountingAccountOptions();
            } elseif ('tax_rate_select' === $type) {
                $field['type'] = 'select';
                $field['options'] = $this->loadTaxRateOptions();
            } elseif ('attachment_list' === $type) {
                // Unlike the *_select pseudo types this keeps its own type: the client
                // renders repeatable rows instead of a plain select.
                $field['groups'] = $this->loadAttachmentGroups($entityClass, (bool) ($field['includeInvoice'] ?? true));
                $field['emptyText'] = $this->translator->trans('workflow.form.attachments_empty');
                $field['addLabel'] = $this->translator->trans('workflow.form.attachments_add');
                $field['selectLabel'] = $this->translator->trans('workflow.form.attachments_select');
                $field['staleLabel'] = $this->translator->trans('workflow.form.attachments_stale');
                $field['removeLabel'] = $this->translator->trans('workflow.form.remove_condition');
                unset($field['includeInvoice']);
            }

            $field = $this->translateField($field);

            // Clock labels are built after the translation pass: "08:00" is not a
            // translation key and must not be looked up as one.
            if ('hour_select' === $type) {
                $field['type'] = 'select';
                $field['options'] = $this->loadHourOptions();
            }

            // For recipientType selects: filter by entity class and resolve %email% placeholder
            if (($field['key'] ?? '') === 'recipientType' && isset($field['options'])) {
                $notificationEmail = $this->settingsService->getNotificationEmail() ?? '–';
                $filtered = [];
                foreach ($field['options'] as $opt) {
                    // Skip options restricted to a different entity
                    if (isset($opt['onlyForEntity']) && $opt['onlyForEntity'] !== $entityClass) {
                        continue;
                    }
                    unset($opt['onlyForEntity']);
                    if (($opt['value'] ?? '') === 'notification_email') {
                        $opt['label'] = str_replace('%email%', $notificationEmail, $opt['label']);
                    }
                    $filtered[] = $opt;
                }
                $field['options'] = $filtered;
            }

            $result[] = $field;
        }

        return $result;
    }

    /**
     * Full-hour options for the scheduling window. Minutes are deliberately not
     * offered: the scheduler runs in 15 minute cron passes, so anything finer
     * would promise a precision the system cannot keep.
     *
     * @return array<int, array{value: int, label: string}>
     */
    private function loadHourOptions(): array
    {
        $options = [];
        for ($hour = 0; $hour <= 23; ++$hour) {
            $options[] = ['value' => $hour, 'label' => sprintf('%02d:00', $hour)];
        }

        return $options;
    }

    /** @return array<int, array{value: int, label: string}> */
    private function loadReservationStatusOptions(): array
    {
        // Ordering by the stored name would order by the seed-time locale;
        // system statuses are labelled from a translation key at render time.
        $statuses = $this->displayNameResolver->sortByDisplayName(
            $this->em->getRepository(ReservationStatus::class)->findAll(),
        );
        $options = [['value' => 0, 'label' => '–']];
        foreach ($statuses as $status) {
            $options[] = ['value' => $status->getId(), 'label' => $this->displayNameResolver->resolve($status)];
        }

        return $options;
    }

    /** @return array<int, array{value: int, label: string}> */
    private function loadReservationOriginOptions(): array
    {
        $origins = $this->em->getRepository(ReservationOrigin::class)->findBy([], ['name' => 'ASC']);
        $options = [['value' => 0, 'label' => '–']];
        foreach ($origins as $origin) {
            $options[] = ['value' => $origin->getId(), 'label' => $origin->getName()];
        }

        return $options;
    }

    /** @return array<int, array{value: int|string, label: string}> */
    private function loadAccountingAccountOptions(): array
    {
        $accounts = $this->accountRepo->findAllOrdered($this->accountingSettingsService->getActivePreset());
        $options = [['value' => '', 'label' => '–']];
        foreach ($accounts as $account) {
            $options[] = [
                'value' => $account->getId(),
                'label' => $account->getAccountNumber().' – '.$account->getName(),
            ];
        }

        return $options;
    }

    /**
     * The tax rates a workflow may be configured with: those the active chart of
     * accounts holds and that apply today.
     *
     * An unscoped list would offer another preset's rates - an SKR04 rate under
     * an active SKR03 - as well as rates that have expired or do not apply yet,
     * none of which an entry booked by the action could carry sensibly.
     *
     * Rates already configured somewhere are kept regardless of both filters: a
     * rate that has since expired is what an existing workflow books with, and
     * dropping it from the list would clear the selection the next time somebody
     * opens that workflow for an unrelated change.
     *
     * @return array<int, array<string, string>>
     */
    private function loadTaxRateOptions(): array
    {
        $preset = $this->accountingSettingsService->getActivePreset();
        $rates = $this->taxRateRepo->findValidAt(new \DateTime('today'), $preset);

        $known = [];
        foreach ($rates as $rate) {
            $known[$rate->getId()] = true;
        }

        foreach ($this->workflowRepository->findReferencedTaxRateIds() as $id) {
            if (!isset($known[$id]) && null !== ($rate = $this->taxRateRepo->find($id))) {
                $rates[] = $rate;
            }
        }

        $options = [['value' => '', 'label' => '–']];
        foreach ($rates as $rate) {
            $options[] = [
                'value' => (string) $rate->getId(),
                'label' => $rate->getName().' ('.number_format($rate->getRateFloat(), 2, ',', '.').' %)',
            ];
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed> Schema field with translated labels and otherwise preserved metadata
     */
    private function translateField(array $field): array
    {
        if (isset($field['label'])) {
            $field['label'] = $this->translator->trans($field['label']);
        }
        if (isset($field['help'])) {
            $field['help'] = $this->translator->trans($field['help']);
        }
        if (isset($field['options']) && is_array($field['options'])) {
            $field['options'] = array_map(function (array $opt) {
                if (isset($opt['label'])) {
                    $opt['label'] = $this->translator->trans($opt['label']);
                }

                return $opt;
            }, $field['options']);
        }

        return $field;
    }

    /**
     * Load templates of the given types, filtered by entity class compatibility.
     *
     * @param string[] $templateTypes
     *
     * @return array<int, array{value: int, label: string}>
     */
    private function loadTemplateOptions(array $templateTypes, string $entityClass): array
    {
        // Map entity class to the single compatible template type
        $entityTemplateTypeMap = [
            \App\Entity\Reservation::class => 'TEMPLATE_RESERVATION_EMAIL',
            \App\Entity\Invoice::class => 'TEMPLATE_INVOICE_EMAIL',
        ];

        // The map narrows the *email* template of an action down to the one type that
        // fits its entity. A field asking for a different family — the invoice PDF
        // layout, say — is loaded exactly as requested, otherwise it would end up
        // with an empty dropdown.
        $compatibleType = $entityTemplateTypeMap[$entityClass] ?? null;
        $typesToLoad = (null !== $compatibleType && in_array($compatibleType, $templateTypes, true))
            ? [$compatibleType]
            : $templateTypes;

        if (empty($typesToLoad)) {
            return [['value' => 0, 'label' => '–']];
        }

        // Workflows name the template; the language variant follows the guest when they run.
        $templates = $this->em->getRepository(Template::class)->loadByTypeName(array_values($typesToLoad), includeVariants: false);
        $options = [['value' => 0, 'label' => '–']];
        foreach ($templates as $template) {
            $options[] = ['value' => $template->getId(), 'label' => $template->getName()];
        }

        return $options;
    }

    /**
     * Builds the grouped list of documents that can be attached to a workflow email.
     *
     * TEMPLATE_INVOICE_PDF is deliberately not offered as a pickable template – the
     * invoice options below use its default template internally, so the user picks
     * "the invoice" rather than "the invoice PDF template".
     *
     * @return array<int, array{label: string, items: array<int, array{key: string, label: string, item: array<string, mixed>}>}>
     */
    private function loadAttachmentGroups(string $entityClass, bool $includeInvoice): array
    {
        $templateTypes = match ($entityClass) {
            \App\Entity\Reservation::class => ['TEMPLATE_FILE_PDF', 'TEMPLATE_RESERVATION_PDF'],
            default => ['TEMPLATE_FILE_PDF'],
        };

        $groups = [];

        $templates = $this->em->getRepository(Template::class)->loadByTypeName($templateTypes, includeVariants: false);
        if (count($templates) > 0) {
            $items = [];
            foreach ($templates as $template) {
                $items[] = [
                    'key' => 'pdf_template:'.$template->getId(),
                    'label' => (string) $template->getName(),
                    'item' => ['type' => 'pdf_template', 'templateId' => $template->getId()],
                ];
            }
            $groups[] = [
                'label' => $this->translator->trans('workflow.form.attachments.group_documents'),
                'items' => $items,
            ];
        }

        $supportsInvoice = in_array($entityClass, [\App\Entity\Reservation::class, \App\Entity\Invoice::class], true);
        if ($includeInvoice && $supportsInvoice) {
            $groups[] = [
                'label' => $this->translator->trans('workflow.form.attachments.group_invoice'),
                'items' => [
                    [
                        'key' => WorkflowAttachmentResolver::TYPE_INVOICE_PDF,
                        'label' => $this->translator->trans('workflow.form.attachments.invoice_pdf'),
                        'item' => ['type' => WorkflowAttachmentResolver::TYPE_INVOICE_PDF],
                    ],
                    [
                        'key' => WorkflowAttachmentResolver::TYPE_INVOICE_PDF_OPEN,
                        'label' => $this->translator->trans('workflow.form.attachments.invoice_pdf_open'),
                        'item' => ['type' => WorkflowAttachmentResolver::TYPE_INVOICE_PDF_OPEN],
                    ],
                ],
            ];
        }

        return $groups;
    }

    private function handleForm(Request $request, Workflow $workflow, bool $isNew): Response
    {
        if ($request->isMethod('POST')) {
            $workflow->setName((string) $request->request->get('name', ''));
            $workflow->setDescription($request->request->get('description') ?: null);
            $workflow->setTriggerType((string) $request->request->get('triggerType', ''));
            $workflow->setTriggerConfig(json_decode($request->request->get('triggerConfig', '{}'), true) ?: []);
            $workflow->setConditions(json_decode($request->request->get('conditions', '[]'), true) ?: []);
            $workflow->setActionType((string) $request->request->get('actionType', ''));
            $workflow->setActionConfig(json_decode($request->request->get('actionConfig', '{}'), true) ?: []);

            $errors = [];
            if ('' === $workflow->getName()) {
                $errors[] = 'workflow.error.name_required';
            }
            if ('' === $workflow->getTriggerType() || !$this->triggerRegistry->has($workflow->getTriggerType())) {
                $errors[] = 'workflow.error.trigger_required';
            }
            if ('' === $workflow->getActionType() || !$this->actionRegistry->has($workflow->getActionType())) {
                $errors[] = 'workflow.error.action_required';
            }

            if (empty($errors)) {
                if ($isNew) {
                    $this->em->persist($workflow);
                }
                $this->em->flush();
                $this->addFlash('success', $isNew ? 'workflow.flash.created' : 'workflow.flash.updated');

                return $this->redirectToRoute('settings.workflows.index');
            }

            foreach ($errors as $error) {
                $this->addFlash('danger', $error);
            }
        }

        $triggerChoices = [];
        foreach ($this->triggerRegistry->getOffered($isNew ? null : $workflow->getTriggerType()) as $trigger) {
            $triggerChoices[] = [
                'type' => $trigger->getType(),
                'label' => $trigger->getLabelKey(),
                'entityClass' => $trigger->getEntityClass(),
                'isEventDriven' => $trigger->isEventDriven(),
                'configSchema' => $trigger->getConfigSchema(),
            ];
        }

        return $this->render('Settings/Workflow/edit.html.twig', [
            'workflow' => $workflow,
            'isNew' => $isNew,
            'triggerChoices' => $triggerChoices,
        ]);
    }

    /**
     * Identifier, number and status values follow the entity's dynamic getter contracts.
     *
     * @return array{
     *     id: mixed,
     *     startDate?: string,
     *     endDate?: string,
     *     room?: string,
     *     booker?: string,
     *     number?: mixed,
     *     date?: string,
     *     status?: mixed
     * }
     */
    private function serializePreviewEntity(object $entity): array
    {
        $data = ['id' => method_exists($entity, 'getId') ? $entity->getId() : null];

        if (method_exists($entity, 'getStartDate') && $entity->getStartDate()) {
            $data['startDate'] = $entity->getStartDate()->format('d.m.Y');
        }
        if (method_exists($entity, 'getVisibleEndDate')) {
            $data['endDate'] = $entity->getVisibleEndDate()->format('d.m.Y');
        }
        if (method_exists($entity, 'getAppartment') && $entity->getAppartment()) {
            $data['room'] = (string) $entity->getAppartment()->getNumber();
        }
        if (method_exists($entity, 'getBooker') && $entity->getBooker()) {
            $booker = $entity->getBooker();
            $data['booker'] = trim($booker->getFirstname().' '.$booker->getLastname());
        }
        if (method_exists($entity, 'getNumber')) {
            $data['number'] = $entity->getNumber();
        }
        if (method_exists($entity, 'getDate') && $entity->getDate()) {
            $data['date'] = $entity->getDate()->format('d.m.Y');
        }
        if (method_exists($entity, 'getStatus')) {
            $data['status'] = $entity->getStatus();
        }

        return $data;
    }
}
