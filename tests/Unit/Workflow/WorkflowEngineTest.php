<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workflow;

use App\Entity\Reservation;
use App\Entity\Workflow;
use App\Repository\WorkflowRepository;
use App\Workflow\Action\WorkflowActionInterface;
use App\Workflow\Action\WorkflowActionRegistry;
use App\Workflow\Condition\WorkflowConditionInterface;
use App\Workflow\Condition\WorkflowConditionRegistry;
use App\Workflow\WorkflowEngine;
use App\Workflow\WorkflowLogService;
use App\Workflow\WorkflowPendingRunService;
use App\Workflow\WorkflowSkippedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WorkflowEngineTest extends TestCase
{
    /** @param list<array{type: string, config?: array<string, mixed>}> $conditions */
    private function makeWorkflow(
        string $triggerType = 'reservation.created',
        string $actionType = 'send_notification_email',
        array $conditions = [],
        bool $enabled = true,
    ): Workflow {
        $wf = new Workflow();
        $wf->setName('Test Workflow');
        $wf->setTriggerType($triggerType);
        $wf->setActionType($actionType);
        $wf->setConditions($conditions);
        $wf->setIsEnabled($enabled);
        $wf->setActionConfig([]);
        $wf->setTriggerConfig([]);

        return $wf;
    }

    /** @param list<Workflow> $workflows */
    private function makeEngine(
        array $workflows,
        WorkflowActionInterface $action,
        ?WorkflowConditionInterface $condition = null,
        ?WorkflowLogService $logService = null,
        ?WorkflowPendingRunService $pendingRuns = null,
    ): WorkflowEngine {
        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn($workflows);

        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);
        $actionRegistry->method('get')->willReturn($action);

        $conditionRegistry = $this->createStub(WorkflowConditionRegistry::class);
        if ($condition !== null) {
            $conditionRegistry->method('get')->willReturn($condition);
        }

        $logService ??= $this->createStub(WorkflowLogService::class);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new WorkflowEngine(
            $workflowRepo,
            $conditionRegistry,
            $actionRegistry,
            $logService,
            new NullLogger(),
            $translator,
            $pendingRuns ?? $this->createStub(WorkflowPendingRunService::class),
        );
    }

    public function testProcessEventExecutesAction(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow();

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::once())
            ->method('execute')
            // The engine adds the trigger type so actions that serve every
            // trigger can word their output for the event that fired.
            ->with([], $entity, ['triggerType' => 'reservation.created'])
            ->willReturn('Email sent');

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logSuccess');

        $engine = $this->makeEngine([$workflow], $action, null, $logService);
        $engine->processEvent('reservation.created', $entity);
    }

    public function testAnActionRaisingItsOwnEventDoesNotStartItsWorkflowAgain(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow(triggerType: 'invoice.sent');
        $engine = null;
        $runs = 0;

        // Like a workflow on "invoice sent" whose action sends the invoice once more
        $action = $this->createStub(WorkflowActionInterface::class);
        $action->method('execute')->willReturnCallback(function () use (&$engine, &$runs, $entity): string {
            ++$runs;
            self::assertInstanceOf(WorkflowEngine::class, $engine);
            $engine->processEvent('invoice.sent', $entity);

            return 'sent';
        });

        $engine = $this->makeEngine([$workflow], $action);
        $engine->processEvent('invoice.sent', $entity);
        // Once it is done, the next event may run it again (the log decides about duplicates)
        $engine->processEvent('invoice.sent', $entity);

        self::assertSame(2, $runs);
    }

    public function testProcessEventSkipsWhenConditionNotMet(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow(conditions: [['type' => 'reservation.has_booker_email', 'config' => []]]);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');

        $condition = $this->createStub(WorkflowConditionInterface::class);
        $condition->method('evaluate')->willReturn(false);

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logSkipped');

        $engine = $this->makeEngine([$workflow], $action, $condition, $logService);
        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventExecutesWhenConditionMet(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow(conditions: [['type' => 'reservation.has_booker_email', 'config' => []]]);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::once())->method('execute')->willReturn('done');

        $condition = $this->createStub(WorkflowConditionInterface::class);
        $condition->method('evaluate')->willReturn(true);

        $engine = $this->makeEngine([$workflow], $action, $condition);
        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventSkipsWhenSecondConditionNotMet(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow(conditions: [
            ['type' => 'cond_a', 'config' => []],
            ['type' => 'cond_b', 'config' => []],
        ]);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');

        $condA = $this->createStub(WorkflowConditionInterface::class);
        $condA->method('evaluate')->willReturn(true);
        $condB = $this->createStub(WorkflowConditionInterface::class);
        $condB->method('evaluate')->willReturn(false);

        $conditionRegistry = $this->createStub(WorkflowConditionRegistry::class);
        $conditionRegistry->method('get')->willReturnMap([
            ['cond_a', $condA],
            ['cond_b', $condB],
        ]);

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn([$workflow]);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logSkipped');

        $engine = new WorkflowEngine(
            $workflowRepo,
            $conditionRegistry,
            $this->createStub(WorkflowActionRegistry::class),
            $logService,
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventExecutesWhenAllConditionsMet(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow(conditions: [
            ['type' => 'cond_a', 'config' => []],
            ['type' => 'cond_b', 'config' => []],
        ]);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::once())->method('execute')->willReturn('done');

        $condA = $this->createStub(WorkflowConditionInterface::class);
        $condA->method('evaluate')->willReturn(true);
        $condB = $this->createStub(WorkflowConditionInterface::class);
        $condB->method('evaluate')->willReturn(true);

        $conditionRegistry = $this->createStub(WorkflowConditionRegistry::class);
        $conditionRegistry->method('get')->willReturnMap([
            ['cond_a', $condA],
            ['cond_b', $condB],
        ]);

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn([$workflow]);

        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);
        $actionRegistry->method('get')->willReturn($action);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $engine = new WorkflowEngine(
            $workflowRepo,
            $conditionRegistry,
            $actionRegistry,
            $this->createStub(WorkflowLogService::class),
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventLogsErrorOnException(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow();

        $action = $this->createStub(WorkflowActionInterface::class);
        $action->method('execute')->willThrowException(new \RuntimeException('Mail server down'));

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logError');

        $engine = $this->makeEngine([$workflow], $action, null, $logService);
        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventHandlesMultipleWorkflows(): void
    {
        $entity = $this->createStub(Reservation::class);
        $wf1 = $this->makeWorkflow();
        $wf2 = $this->makeWorkflow();

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::exactly(2))->method('execute')->willReturn('done');

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn([$wf1, $wf2]);

        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);
        $actionRegistry->method('get')->willReturn($action);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $engine = new WorkflowEngine(
            $workflowRepo,
            $this->createStub(WorkflowConditionRegistry::class),
            $actionRegistry,
            $this->createStub(WorkflowLogService::class),
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processEvent('reservation.created', $entity);
    }

    public function testOneFailingWorkflowDoesNotBlockOthers(): void
    {
        $entity = $this->createStub(Reservation::class);
        $wf1 = $this->makeWorkflow(actionType: 'failing');
        $wf2 = $this->makeWorkflow(actionType: 'succeeding');

        $failingAction = $this->createStub(WorkflowActionInterface::class);
        $failingAction->method('execute')->willThrowException(new \RuntimeException('fail'));

        $succeedingAction = $this->createStub(WorkflowActionInterface::class);
        $succeedingAction->method('execute')->willReturn('ok');

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn([$wf1, $wf2]);

        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);
        $actionRegistry->method('get')->willReturnMap([
            ['failing', $failingAction],
            ['succeeding', $succeedingAction],
        ]);

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logError');
        $logService->expects(self::once())->method('logSuccess');

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $engine = new WorkflowEngine(
            $workflowRepo,
            $this->createStub(WorkflowConditionRegistry::class),
            $actionRegistry,
            $logService,
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessEventSkipsDuplicates(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(42);

        $workflow = $this->makeWorkflow();
        $ref = new \ReflectionProperty(Workflow::class, 'id');
        $ref->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');

        $logService = $this->createStub(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(true);

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $workflowRepo->method('findActiveByTriggerType')->willReturn([$workflow]);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);

        $engine = new WorkflowEngine(
            $workflowRepo,
            $this->createStub(WorkflowConditionRegistry::class),
            $actionRegistry,
            $logService,
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessScheduledWorkflowSkipsDuplicates(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(42);

        $workflow = $this->makeWorkflow();

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');

        $logService = $this->createStub(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(true);

        $workflowRepo = $this->createStub(WorkflowRepository::class);
        $actionRegistry = $this->createStub(WorkflowActionRegistry::class);

        // We need a real workflow ID for dedup check — simulate via reflection
        $ref = new \ReflectionProperty(Workflow::class, 'id');
        $ref->setValue($workflow, 1);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $engine = new WorkflowEngine(
            $workflowRepo,
            $this->createStub(WorkflowConditionRegistry::class),
            $actionRegistry,
            $logService,
            new NullLogger(),
            $translator,
            $this->createStub(WorkflowPendingRunService::class),
        );

        $engine->processScheduledWorkflow($workflow, $entity);
    }

    public function testProcessEventLogsSkippedWhenActionThrowsWorkflowSkippedException(): void
    {
        $entity = $this->createStub(Reservation::class);
        $workflow = $this->makeWorkflow();

        $action = $this->createStub(WorkflowActionInterface::class);
        $action->method('execute')->willThrowException(new WorkflowSkippedException('Template not configured'));

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->expects(self::once())->method('logSkipped')->with($workflow, $entity, 'Template not configured');
        $logService->expects(self::never())->method('logSuccess');
        $logService->expects(self::never())->method('logError');

        $engine = $this->makeEngine([$workflow], $action, null, $logService);
        $engine->processEvent('reservation.created', $entity);
    }

    public function testProcessScheduledWorkflowDoesNotLogSkippedWhenConditionNotMet(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(99);

        $workflow = $this->makeWorkflow(conditions: [['type' => 'reservation.has_booker_email', 'config' => []]]);

        $ref = new \ReflectionProperty(Workflow::class, 'id');
        $ref->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');

        $condition = $this->createStub(WorkflowConditionInterface::class);
        $condition->method('evaluate')->willReturn(false);

        $logService = $this->createMock(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(false);
        $logService->expects(self::never())->method('logSkipped');

        $engine = $this->makeEngine([$workflow], $action, $condition, $logService);
        $engine->processScheduledWorkflow($workflow, $entity);
    }

    public function testADelayedWorkflowIsScheduledInsteadOfRun(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(7);
        $workflow = $this->makeWorkflow();
        $workflow->setTriggerConfig(['delayMinutes' => '30']);
        (new \ReflectionProperty(Workflow::class, 'id'))->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');
        $pendingRuns = $this->createMock(WorkflowPendingRunService::class);
        $pendingRuns->expects(self::once())->method('schedule')
            ->with($workflow, $entity, 7, ['allReservations' => [$entity]], 30);

        $this->makeEngine([$workflow], $action, pendingRuns: $pendingRuns)
            ->processEvent('reservation.created', $entity, ['allReservations' => [$entity]]);
    }

    public function testADelayedWorkflowThatAlreadyRanIsNotScheduledAgain(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(7);
        $workflow = $this->makeWorkflow();
        $workflow->setTriggerConfig(['delayMinutes' => 30]);
        (new \ReflectionProperty(Workflow::class, 'id'))->setValue($workflow, 1);

        $logService = $this->createStub(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(true);
        $pendingRuns = $this->createMock(WorkflowPendingRunService::class);
        $pendingRuns->expects(self::never())->method('schedule');

        $this->makeEngine([$workflow], $this->createStub(WorkflowActionInterface::class), logService: $logService, pendingRuns: $pendingRuns)
            ->processEvent('reservation.created', $entity);
    }

    public function testAPendingRunLogsAConditionThatNoLongerHolds(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(7);
        $workflow = $this->makeWorkflow(conditions: [['type' => 'reservation.status_is', 'config' => []]]);
        (new \ReflectionProperty(Workflow::class, 'id'))->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');
        $condition = $this->createStub(WorkflowConditionInterface::class);
        $condition->method('evaluate')->willReturn(false);
        $logService = $this->createMock(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(false);
        $logService->expects(self::once())->method('logSkipped')->with($workflow, $entity, 'workflow.log.condition_not_met');

        $executed = $this->makeEngine([$workflow], $action, $condition, $logService)->processPendingRun($workflow, $entity, []);

        self::assertFalse($executed);
    }

    public function testAPendingRunExecutesTheActionWithItsContext(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(7);
        $workflow = $this->makeWorkflow();
        (new \ReflectionProperty(Workflow::class, 'id'))->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::once())->method('execute')
            ->with([], $entity, ['allReservations' => [$entity], 'triggerType' => 'reservation.created'])
            ->willReturn('done');

        $executed = $this->makeEngine([$workflow], $action)->processPendingRun($workflow, $entity, ['allReservations' => [$entity]]);

        self::assertTrue($executed);
    }

    public function testAPendingRunThatAlreadyRanIsNotRepeated(): void
    {
        $entity = $this->createStub(Reservation::class);
        $entity->method('getId')->willReturn(7);
        $workflow = $this->makeWorkflow();
        (new \ReflectionProperty(Workflow::class, 'id'))->setValue($workflow, 1);

        $action = $this->createMock(WorkflowActionInterface::class);
        $action->expects(self::never())->method('execute');
        $logService = $this->createStub(WorkflowLogService::class);
        $logService->method('hasBeenProcessed')->willReturn(true);

        self::assertFalse($this->makeEngine([$workflow], $action, logService: $logService)->processPendingRun($workflow, $entity, []));
    }
}
