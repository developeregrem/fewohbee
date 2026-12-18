<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Reservation;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\WorkflowPendingRun;
use App\Workflow\WorkflowEngine;
use App\Workflow\WorkflowPendingRunService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Delayed event-driven workflows (WorkflowDelay): the event keeps a pending run, the cron command
 * carries it out once it is due, with the conditions checked only then, and an admin can discard
 * it from the workflow's log before.
 */
final class WorkflowDelayTest extends WebTestCase
{
    private const SYSTEM_CODE_PREFIX = 'test_delay_';

    private int $notificationsBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->removeTestWorkflows();
        $this->notificationsBefore = (int) $this->conn()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM notifications');
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->removeTestWorkflows();
        $this->conn()->executeStatement('DELETE FROM notifications WHERE id > ?', [$this->notificationsBefore]);
        parent::tearDown();
    }

    public function testAnEventOfADelayedWorkflowIsKeptForLater(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('kept', 60);
        [$reservationId] = $this->reservationIds();
        $reservation = $this->em()->find(Reservation::class, $reservationId);
        self::assertNotNull($reservation);

        $engine = static::getContainer()->get(WorkflowEngine::class);
        $engine->processEvent('reservation.created', $reservation, ['allReservations' => [$reservation]]);
        $engine->processEvent('reservation.created', $reservation, ['allReservations' => [$reservation]]);

        self::assertSame(0, $this->countLogs($workflowId), 'A delayed workflow must not run when the event takes place.');
        $runs = $this->pendingRuns($workflowId);
        self::assertCount(1, $runs, 'A second event for the same record must not keep a second run.');
        self::assertSame($reservationId, (int) $runs[0]['entity_id']);
        $dueIn = (new \DateTimeImmutable($runs[0]['due_at']))->getTimestamp() - time();
        self::assertEqualsWithDelta(3600, $dueIn, 120);
        self::assertSame(
            ['allReservations' => [['__entity' => Reservation::class, 'id' => $reservationId]]],
            json_decode($runs[0]['context'], true, 512, JSON_THROW_ON_ERROR),
            'Entities of the context are kept as references.',
        );
    }

    public function testARunTakesPlaceInTheNameOfWhoCausedItWithItsContextLoadedAnew(): void
    {
        self::bootKernel();
        $admin = $this->createAdmin();
        $workflowId = $this->insertWorkflow('as_user', 15);
        [$reservationId, $otherId] = $this->reservationIds();
        $runId = $this->insertPendingRun($workflowId, $reservationId, '-1 minute', $admin->getId());
        $this->conn()->executeStatement('UPDATE workflow_pending_runs SET context = ? WHERE id = ?', [
            json_encode(['allReservations' => [
                ['__entity' => Reservation::class, 'id' => $reservationId],
                ['__entity' => Reservation::class, 'id' => 999999999],
                ['__entity' => Reservation::class, 'id' => $otherId],
            ], 'previousStatus' => ['__entity' => Reservation::class, 'id' => 999999999], 'note' => 'kept'], JSON_THROW_ON_ERROR),
            $runId,
        ]);
        $service = static::getContainer()->get(WorkflowPendingRunService::class);
        $security = static::getContainer()->get(Security::class);
        $run = $this->em()->find(WorkflowPendingRun::class, $runId);
        self::assertNotNull($run);

        $context = $service->contextOf($run);
        $user = $service->runAs($run, static fn (): ?string => $security->getUser()?->getUserIdentifier());

        self::assertSame([$reservationId, $otherId], array_map(static fn (Reservation $r): ?int => $r->getId(), $context['allReservations']),
            'A record deleted meanwhile drops out of a list.');
        self::assertNull($context['previousStatus']);
        self::assertSame('kept', $context['note']);
        self::assertSame($admin->getUserIdentifier(), $user, 'Mails of the run know who caused it (app.user).');
        self::assertNull($security->getUser(), 'Afterwards nobody is signed in again, as before in the cron command.');
    }

    public function testAWorkflowWithoutDelayStillRunsAtOnce(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('at_once', 0);
        [$reservationId] = $this->reservationIds();
        $reservation = $this->em()->find(Reservation::class, $reservationId);
        self::assertNotNull($reservation);

        static::getContainer()->get(WorkflowEngine::class)->processEvent('reservation.created', $reservation);

        self::assertSame(1, $this->countLogs($workflowId, 'success'));
        self::assertSame([], $this->pendingRuns($workflowId));
    }

    public function testTheCommandRunsDueRunsAndKeepsTheOthers(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('due', 60);
        [$dueId, $laterId] = $this->reservationIds();
        $this->insertPendingRun($workflowId, $dueId, '-5 minutes');
        $this->insertPendingRun($workflowId, $laterId, '+50 minutes');

        self::assertSame(0, $this->runWorkflowCommand());

        self::assertSame([$dueId], $this->loggedEntityIds($workflowId, 'success'));
        self::assertSame([$laterId], array_map(static fn (array $run): int => (int) $run['entity_id'], $this->pendingRuns($workflowId)));
    }

    public function testADueRunChecksItsConditionsWhenItRuns(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('condition', 60, [['type' => 'reservation.status_is', 'config' => ['statusId' => -1]]]);
        [$reservationId] = $this->reservationIds();
        $this->insertPendingRun($workflowId, $reservationId, '-1 minute');

        $this->runWorkflowCommand();

        self::assertSame([$reservationId], $this->loggedEntityIds($workflowId, 'skipped'),
            'A condition that no longer holds is logged as a skip, like for an event.');
        self::assertSame(0, $this->countLogs($workflowId, 'success'));
        self::assertSame([], $this->pendingRuns($workflowId));
    }

    public function testARunForADeletedRecordIsDropped(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('deleted', 60);
        $this->insertPendingRun($workflowId, 999999999, '-1 minute');

        $this->runWorkflowCommand();

        self::assertSame(0, $this->countLogs($workflowId));
        self::assertSame([], $this->pendingRuns($workflowId));
    }

    public function testARunOfADisabledWorkflowIsSkipped(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('disabled', 60);
        $this->conn()->executeStatement('UPDATE workflows SET is_enabled = 0 WHERE id = ?', [$workflowId]);
        [$reservationId] = $this->reservationIds();
        $this->insertPendingRun($workflowId, $reservationId, '-1 minute');

        $this->runWorkflowCommand();

        self::assertSame([$reservationId], $this->loggedEntityIds($workflowId, 'skipped'));
        self::assertSame([], $this->pendingRuns($workflowId));
    }

    public function testTheDryRunListsDueRunsWithoutRunningThem(): void
    {
        self::bootKernel();
        $workflowId = $this->insertWorkflow('dry_run', 60);
        [$reservationId] = $this->reservationIds();
        $this->insertPendingRun($workflowId, $reservationId, '-1 minute');

        $tester = new CommandTester((new Application(self::$kernel))->find('workflow:process-scheduled'));
        $tester->execute(['--dry-run' => true]);

        self::assertStringContainsString(sprintf('Delayed workflow "Test dry_run" would process %s#%d', Reservation::class, $reservationId), $tester->getDisplay());
        self::assertSame(0, $this->countLogs($workflowId));
        self::assertCount(1, $this->pendingRuns($workflowId));
    }

    public function testOnlyEventDrivenTriggersOfferADelay(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createAdmin());

        $keys = function (string $triggerType) use ($client): array {
            $client->request('POST', '/settings/workflows/compatible-options', ['triggerType' => $triggerType]);
            self::assertResponseIsSuccessful();
            $options = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

            return array_column($options['triggerConfigSchema'] ?? [], null, 'key');
        };

        $eventFields = $keys('reservation.created');
        self::assertArrayHasKey('delayMinutes', $eventFields);
        self::assertSame([0, 15, 30, 60, 120, 360, 720, 1440], array_column($eventFields['delayMinutes']['options'], 'value'));
        self::assertStringNotContainsString('workflow.trigger', $eventFields['delayMinutes']['options'][3]['label']);
        self::assertArrayNotHasKey('delayMinutes', $keys('reservation.days_before_start'));
    }

    public function testAnAdminCanDiscardAPendingRunFromTheLog(): void
    {
        $client = static::createClient();
        $admin = $this->createAdmin();
        $client->loginUser($admin);
        $workflowId = $this->insertWorkflow('discard', 120);
        [$reservationId] = $this->reservationIds();
        $runId = $this->insertPendingRun($workflowId, $reservationId, '+100 minutes', $admin->getId());

        $crawler = $client->request('GET', sprintf('/settings/workflows/%d/logs', $workflowId));
        self::assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('tr[data-pending-run="%d"]', $runId));
        self::assertCount(1, $row);
        self::assertStringContainsString('Test Admin', $row->text());
        $popover = (string) $crawler->filter(sprintf('#workflow-pending-cancel-%d', $runId))->attr('data-bs-content');
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $popover, $token));

        $client->request('DELETE', sprintf('/settings/workflows/pending/%d', $runId), ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $this->pendingRuns($workflowId));

        $client->request('DELETE', sprintf('/settings/workflows/pending/%d', $runId), ['_token' => $token[1]]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->pendingRuns($workflowId));
        self::assertSame([$reservationId], $this->loggedEntityIds($workflowId, 'skipped'));
        self::assertStringContainsString('Test Admin', (string) $this->conn()->fetchOne(
            'SELECT message FROM workflow_logs WHERE workflow_id = ?', [$workflowId]
        ));

        $crawler = $client->request('GET', sprintf('/settings/workflows/%d/logs', $workflowId));
        self::assertCount(0, $crawler->filter('tr[data-pending-run]'));
    }

    private function runWorkflowCommand(): int
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('workflow:process-scheduled'));

        return $tester->execute([]);
    }

    /** @param list<array{type: string, config: array<string, mixed>}> $conditions */
    private function insertWorkflow(string $code, int $delayMinutes, array $conditions = []): int
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->conn()->executeStatement(
            'INSERT INTO workflows (name, description, is_enabled, is_system, system_code, trigger_type, trigger_config, conditions, action_type, action_config, priority, created_at, updated_at)
             VALUES (:name, NULL, 1, 0, :code, :triggerType, :triggerConfig, :conditions, :actionType, :actionConfig, 0, :now, :now)',
            [
                'name' => 'Test '.$code,
                'code' => self::SYSTEM_CODE_PREFIX.$code,
                'triggerType' => 'reservation.created',
                'triggerConfig' => json_encode(['delayMinutes' => $delayMinutes], JSON_THROW_ON_ERROR),
                'conditions' => json_encode($conditions, JSON_THROW_ON_ERROR),
                'actionType' => 'create_in_app_notification',
                'actionConfig' => json_encode(['severity' => 'info'], JSON_THROW_ON_ERROR),
                'now' => $now,
            ],
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function insertPendingRun(int $workflowId, int $reservationId, string $dueIn, ?int $userId = null): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO workflow_pending_runs (workflow_id, triggered_by_id, entity_class, entity_id, context, due_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $workflowId,
                $userId,
                Reservation::class,
                $reservationId,
                json_encode(['allReservations' => [['__entity' => Reservation::class, 'id' => $reservationId]]], JSON_THROW_ON_ERROR),
                (new \DateTimeImmutable($dueIn))->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );

        return (int) $this->conn()->lastInsertId();
    }

    /** @return list<int> two reservations of the sample data */
    private function reservationIds(): array
    {
        $ids = array_map('intval', $this->conn()->fetchFirstColumn('SELECT id FROM reservations ORDER BY id LIMIT 2'));
        self::assertCount(2, $ids, 'The sample data must contain reservations.');

        return $ids;
    }

    /** @return list<array<string, mixed>> */
    private function pendingRuns(int $workflowId): array
    {
        return $this->conn()->fetchAllAssociative('SELECT * FROM workflow_pending_runs WHERE workflow_id = ? ORDER BY id', [$workflowId]);
    }

    private function countLogs(int $workflowId, ?string $status = null): int
    {
        return null === $status
            ? (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM workflow_logs WHERE workflow_id = ?', [$workflowId])
            : (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM workflow_logs WHERE workflow_id = ? AND status = ?', [$workflowId, $status]);
    }

    /** @return list<int> */
    private function loggedEntityIds(int $workflowId, string $status): array
    {
        return array_map('intval', $this->conn()->fetchFirstColumn(
            'SELECT entity_id FROM workflow_logs WHERE workflow_id = ? AND status = ? ORDER BY id',
            [$workflowId, $status],
        ));
    }

    private function createAdmin(): User
    {
        $role = $this->em()->getRepository(Role::class)->findOneBy(['role' => 'ROLE_ADMIN']);
        self::assertNotNull($role);
        $user = new User();
        $user->setUsername('delay-'.bin2hex(random_bytes(4)))->setFirstname('Test')->setLastname('Admin')
            ->setEmail(sprintf('delay+%s@example.com', bin2hex(random_bytes(3))))->setPassword('not-used-for-login')->setActive(true);
        $user->setRoleEntities([$role]);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function removeTestWorkflows(): void
    {
        $ids = $this->conn()->fetchFirstColumn('SELECT id FROM workflows WHERE system_code LIKE ?', [self::SYSTEM_CODE_PREFIX.'%']);
        foreach ($ids as $id) {
            $this->conn()->executeStatement('DELETE FROM workflow_logs WHERE workflow_id = ?', [$id]);
            $this->conn()->executeStatement('DELETE FROM workflow_pending_runs WHERE workflow_id = ?', [$id]);
            $this->conn()->executeStatement('DELETE FROM workflows WHERE id = ?', [$id]);
        }
        $this->conn()->executeStatement("DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.username LIKE 'delay-%'");
        $this->conn()->executeStatement("DELETE FROM users WHERE username LIKE 'delay-%'");
    }

    private function em(): EntityManagerInterface
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function conn(): Connection
    {
        return $this->em()->getConnection();
    }
}
