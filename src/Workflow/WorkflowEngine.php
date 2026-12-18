<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\Workflow;
use App\Repository\WorkflowRepository;
use App\Workflow\Action\WorkflowActionRegistry;
use App\Workflow\Condition\WorkflowConditionRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class WorkflowEngine
{
    /**
     * The workflows running for an entity right now, keyed by workflow and entity. An action can
     * raise the event of its own trigger again (a workflow on "invoice sent" that sends the
     * invoice); it is logged only once the action is done, so without this it would start
     * itself over and over.
     *
     * @var array<string, true>
     */
    private array $running = [];

    public function __construct(
        private readonly WorkflowRepository $workflowRepository,
        private readonly WorkflowConditionRegistry $conditionRegistry,
        private readonly WorkflowActionRegistry $actionRegistry,
        private readonly WorkflowLogService $logService,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly WorkflowPendingRunService $pendingRuns,
    ) {
    }

    /**
     * Process all active workflows for an event-driven trigger. A workflow with a delay
     * (WorkflowDelay) is kept as a pending run instead and runs later, see processPendingRun().
     *
     * @param object $entity The entity that caused the event
     * @param array<string, mixed> $context Extra data (e.g. previousStatus, booker, allReservations)
     */
    public function processEvent(string $triggerType, object $entity, array $context = []): void
    {
        $workflows = $this->workflowRepository->findActiveByTriggerType($triggerType);

        foreach ($workflows as $workflow) {
            // Skip if this workflow already ran successfully for this entity (same dedup as scheduled workflows)
            if (null !== $workflow->getId() && method_exists($entity, 'getId') && null !== $entity->getId()) {
                if ($this->logService->hasBeenProcessed($workflow->getId(), $entity::class, $entity->getId())) {
                    continue;
                }
            }

            $key = spl_object_id($workflow).':'.spl_object_id($entity);
            if (isset($this->running[$key])) {
                continue;
            }

            $delay = $workflow->getDelayMinutes();
            $entityId = method_exists($entity, 'getId') ? $entity->getId() : null;
            if ($delay > 0 && null !== $workflow->getId() && is_int($entityId)) {
                $this->pendingRuns->schedule($workflow, $entity, $entityId, $context, $delay);
                continue;
            }

            $this->running[$key] = true;
            try {
                $this->executeWorkflow($workflow, $entity, $context, logConditionSkip: true);
            } finally {
                unset($this->running[$key]);
            }
        }
    }

    /**
     * A delayed run that is due (WorkflowPendingRun): its conditions are checked now, so that a
     * change in the meantime counts, e.g. a cancelled booking. A skip is logged, as for an
     * event. Returns true if the action was executed.
     *
     * @param array<string, mixed> $context the event's context, loaded anew
     */
    public function processPendingRun(Workflow $workflow, object $entity, array $context): bool
    {
        if (null !== $workflow->getId() && method_exists($entity, 'getId') && null !== $entity->getId()) {
            if ($this->logService->hasBeenProcessed($workflow->getId(), $entity::class, $entity->getId())) {
                return false;
            }
        }

        $key = spl_object_id($workflow).':'.spl_object_id($entity);
        $this->running[$key] = true;
        try {
            return $this->executeWorkflow($workflow, $entity, $context, logConditionSkip: true);
        } finally {
            unset($this->running[$key]);
        }
    }

    /**
     * Process a single time-based workflow for a specific entity.
     * Includes deduplication check via WorkflowLog.
     * Returns true if the action was executed, false if skipped (dedup or condition not met).
     *
     * @param array<string, mixed> $context Extra scheduler metadata
     */
    public function processScheduledWorkflow(Workflow $workflow, object $entity, array $context = []): bool
    {
        if (null !== $workflow->getId() && method_exists($entity, 'getId') && null !== $entity->getId()) {
            if ($this->logService->hasBeenProcessed($workflow->getId(), $entity::class, $entity->getId())) {
                return false;
            }
        }

        return $this->executeWorkflow($workflow, $entity, $context, logConditionSkip: false);
    }

    /** @param array<string, mixed> $context Event or scheduler metadata */
    private function executeWorkflow(Workflow $workflow, mixed $entity, array $context, bool $logConditionSkip = true): bool
    {
        // Actions that work with every trigger need to know which one fired, or
        // they cannot word their output correctly. Taken from the workflow rather
        // than the caller so the event-driven and the scheduled path agree.
        $context['triggerType'] ??= $workflow->getTriggerType();

        try {
            foreach ($workflow->getConditions() as $conditionDef) {
                $condition = $this->conditionRegistry->get($conditionDef['type']);
                if (!$condition->evaluate($conditionDef['config'] ?? [], $entity, $context)) {
                    if ($logConditionSkip) {
                        $this->logService->logSkipped($workflow, $entity, $this->translator->trans('workflow.log.condition_not_met'));
                    }

                    return false;
                }
            }

            $action = $this->actionRegistry->get($workflow->getActionType());
            $summary = $action->execute($workflow->getActionConfig(), $entity, $context);
            $this->logService->logSuccess($workflow, $entity, $summary);

            return true;
        } catch (WorkflowSkippedException $e) {
            $this->logService->logSkipped($workflow, $entity, $e->getMessage());

            return false;
        } catch (\Throwable $e) {
            $this->logService->logError($workflow, $entity, $e->getMessage());
            $workflowName = $workflow->isSystem() ? $this->translator->trans($workflow->getName()) : $workflow->getName();
            $this->logger->error('Workflow execution failed', [
                'workflow_id' => $workflow->getId(),
                'workflow_name' => $workflowName,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
