<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\WorkflowLogRepository;
use App\Repository\WorkflowRepository;
use App\Workflow\Condition\WorkflowConditionRegistry;
use App\Workflow\Trigger\MonthlyScheduleTrigger;
use App\Workflow\Trigger\ScheduleWindow;
use App\Workflow\Trigger\WorkflowTriggerRegistry;
use App\Workflow\WorkflowEngine;
use App\Workflow\WorkflowLogService;
use App\Workflow\WorkflowPendingRunService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: 'workflow:process-scheduled',
    description: 'Process all active time-based workflows and the delayed runs that are due (run via cron every 15 minutes).',
)]
class ProcessScheduledWorkflowsCommand extends Command
{
    public function __construct(
        private readonly WorkflowRepository $workflowRepository,
        private readonly WorkflowLogRepository $workflowLogRepository,
        private readonly WorkflowTriggerRegistry $triggerRegistry,
        private readonly WorkflowConditionRegistry $conditionRegistry,
        private readonly WorkflowEngine $engine,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requestStack,
        private readonly WorkflowPendingRunService $pendingRuns,
        private readonly WorkflowLogService $logService,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show which records would be processed without executing any actions.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        // Some services (e.g. ReservationService::getTotalPricesForTemplate) use the session
        // as a temporary store. In CLI context there is no request/session, so we push a
        // synthetic request with an in-memory session to satisfy those dependencies.
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);

        $this->processPendingRuns($io, $dryRun);

        // Collect all time-based trigger type keys
        $timeBasedTypes = array_map(
            fn ($trigger) => $trigger->getType(),
            $this->triggerRegistry->getTimeBased()
        );

        if (empty($timeBasedTypes)) {
            $io->note('No time-based triggers registered.');

            return Command::SUCCESS;
        }

        $workflows = $this->workflowRepository->findActiveByTriggerTypes($timeBasedTypes);

        if (empty($workflows)) {
            $io->note('No active time-based workflows found.');

            return Command::SUCCESS;
        }

        $totalCandidates = 0;
        $totalExecuted = 0;
        $now = new \DateTimeImmutable();

        foreach ($workflows as $workflow) {
            $triggerType = $workflow->getTriggerType();

            if (!$this->triggerRegistry->has($triggerType)) {
                $this->logger->warning('Scheduled workflow has unknown trigger type', [
                    'workflow_id' => $workflow->getId(),
                    'trigger_type' => $triggerType,
                ]);
                continue;
            }

            $trigger = $this->triggerRegistry->get($triggerType);
            $workflowId = $workflow->getId();

            // Weekday and hour window. Records of an excluded day are not lost: the
            // next allowed run widens its date range to cover them (ScheduleWindow).
            $window = ScheduleWindow::fromConfig($workflow->getTriggerConfig());
            if (!$window->shouldRunNow($now)) {
                if ($dryRun) {
                    $io->writeln(sprintf(
                        '[dry-run] Workflow "%s" is outside its schedule window (runs from %02d:00 on allowed weekdays)',
                        $workflow->getName(),
                        $window->getHour()
                    ));
                }
                continue;
            }

            // Handle monthly schedule triggers separately
            if ($trigger instanceof MonthlyScheduleTrigger) {
                $matchedDay = $trigger->matchingDay($workflow->getTriggerConfig(), $now);
                if (null === $matchedDay) {
                    continue;
                }

                // These workflows carry no entity, so the log dedup below cannot cover
                // them; without this check every cron pass of the day would fire again.
                if (null !== $workflowId && $this->workflowLogRepository->hasEntitylessSuccessSince($workflowId, $matchedDay)) {
                    continue;
                }

                if ($dryRun) {
                    $io->writeln(sprintf('[dry-run] Monthly workflow "%s" would fire today', $workflow->getName()));
                    ++$totalExecuted;
                    continue;
                }

                if ($this->engine->processScheduledWorkflow($workflow, new \stdClass())) {
                    ++$totalExecuted;
                }
                continue;
            }

            // --- Two-phase entity loading + batch dedup ---

            // Phase 1: load only IDs (cheap scalar query, uses index)
            $entityIds = $trigger->findMatchingIds($this->em, $workflow->getTriggerConfig(), 500);

            if (empty($entityIds)) {
                continue;
            }

            $entityClass = $trigger->getEntityClass();
            if (null === $entityClass) {
                throw new \LogicException(sprintf(
                    'Scheduled trigger "%s" returned entity IDs without an entity class.',
                    $triggerType,
                ));
            }

            // Phase 2: batch dedup — one query instead of N individual checks
            $processedIds = $workflowId !== null
                ? $this->workflowLogRepository->findProcessedEntityIds($workflowId, $entityClass)
                : [];

            $pendingIds = array_filter($entityIds, fn (int $id) => !isset($processedIds[$id]));

            if (empty($pendingIds)) {
                continue;
            }

            $totalCandidates += count($pendingIds);

            // Phase 3: load full entities only for pending IDs
            $entities = $this->em->getRepository($entityClass)->findBy(['id' => array_values($pendingIds)]);

            foreach ($entities as $entity) {
                // Evaluate all conditions (AND logic, same as engine but without logging)
                $conditionsMet = true;
                foreach ($workflow->getConditions() as $conditionDef) {
                    if ($this->conditionRegistry->has($conditionDef['type'])) {
                        $condition = $this->conditionRegistry->get($conditionDef['type']);
                        if (!$condition->evaluate($conditionDef['config'] ?? [], $entity, [])) {
                            $conditionsMet = false;
                            break;
                        }
                    }
                }
                if (!$conditionsMet) {
                    continue;
                }

                if ($dryRun) {
                    $entityId = method_exists($entity, 'getId') ? $entity->getId() : '?';
                    $io->writeln(sprintf(
                        '[dry-run] Workflow "%s" would process %s#%s',
                        $workflow->getName(),
                        $entity::class,
                        $entityId
                    ));
                    ++$totalExecuted;
                    continue;
                }

                if ($this->engine->processScheduledWorkflow($workflow, $entity)) {
                    ++$totalExecuted;
                }
            }
        }

        if ($dryRun) {
            $io->note(sprintf('[dry-run] %d action(s) would be executed (%d candidates checked).', $totalExecuted, $totalCandidates));
        } else {
            $io->success(sprintf('%d action(s) executed (%d candidates checked).', $totalExecuted, $totalCandidates));
            $this->logger->info('workflow:process-scheduled completed', [
                'candidates' => $totalCandidates,
                'executed' => $totalExecuted,
            ]);
        }

        return Command::SUCCESS;
    }

    /**
     * Delayed runs of event-driven workflows (WorkflowDelay) that are due. Each is taken off the
     * list before it runs, so it runs at most once, even if two passes overlap or the action
     * fails.
     */
    private function processPendingRuns(SymfonyStyle $io, bool $dryRun): void
    {
        $executed = 0;
        $due = $this->pendingRuns->due(new \DateTimeImmutable());
        foreach ($due as $run) {
            $workflow = $run->getWorkflow();
            if ($dryRun) {
                $io->writeln(sprintf(
                    '[dry-run] Delayed workflow "%s" would process %s#%d',
                    $workflow->getName(),
                    $run->getEntityClass(),
                    $run->getEntityId(),
                ));
                continue;
            }

            $entity = $this->pendingRuns->entityOf($run);
            $context = $this->pendingRuns->contextOf($run);
            if (!$this->pendingRuns->claim($run)) {
                continue;
            }
            if (null === $entity) {
                continue;
            }
            if (!$workflow->isEnabled()) {
                $this->logService->logSkipped($workflow, $entity, $this->translator->trans('workflow.log.delayed_disabled'));
                continue;
            }

            // A failure of the action is logged by the engine, like for an event
            if ($this->pendingRuns->runAs($run, fn (): bool => $this->engine->processPendingRun($workflow, $entity, $context))) {
                ++$executed;
            }
        }

        if (!$dryRun && [] !== $due) {
            $io->writeln(sprintf('%d delayed action(s) executed (%d due).', $executed, count($due)));
        }
    }
}
