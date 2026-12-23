<?php

declare(strict_types=1);

namespace App\Workflow;

use App\Entity\User;
use App\Entity\Workflow;
use App\Entity\WorkflowPendingRun;
use App\Repository\WorkflowPendingRunRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Delayed runs of event-driven workflows (WorkflowDelay): kept when the event takes place, and
 * carried out by the cron command once they are due, with the entity and the event's context
 * loaded anew, in the name of the user who caused the event.
 *
 * The context is stored as references: an entity becomes its class and id, a list of them a
 * list of references. Whatever was deleted meanwhile comes back as null, or is left out of a
 * list.
 */
class WorkflowPendingRunService
{
    private const REFERENCE = '__entity';

    public function __construct(
        private readonly WorkflowPendingRunRepository $runs,
        private readonly WorkflowLogService $logService,
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Keeps the run of $workflow for $entity until $delayMinutes have passed. A run already
     * waiting for both stays as it is: the event that came first counts.
     *
     * @param array<string, mixed> $context
     */
    public function schedule(Workflow $workflow, object $entity, int $entityId, array $context, int $delayMinutes): void
    {
        unset($context['triggerType']);
        $packed = $this->pack($context);
        $user = $this->security->getUser();
        $this->runs->add(
            $workflow,
            $this->em->getClassMetadata($entity::class)->getName(),
            $entityId,
            is_array($packed) ? $packed : [],
            new \DateTimeImmutable(sprintf('+%d minutes', $delayMinutes)),
            $user instanceof User ? $user : null,
        );
    }

    /** @return list<WorkflowPendingRun> */
    public function due(\DateTimeImmutable $now, int $limit = 200): array
    {
        return $this->runs->findDue($now, $limit);
    }

    /** @return list<WorkflowPendingRun> */
    public function pendingOf(Workflow $workflow): array
    {
        return $this->runs->findByWorkflow($workflow);
    }

    /** See WorkflowPendingRunRepository::claim() */
    public function claim(WorkflowPendingRun $run): bool
    {
        return $this->runs->claim($run);
    }

    /** The entity the run is for; null when it was deleted meanwhile. */
    public function entityOf(WorkflowPendingRun $run): ?object
    {
        return class_exists($run->getEntityClass()) ? $this->em->find($run->getEntityClass(), $run->getEntityId()) : null;
    }

    /** @return array<string, mixed> the event's context as it is now */
    public function contextOf(WorkflowPendingRun $run): array
    {
        $context = $this->unpack($run->getContext());

        return is_array($context) ? $context : [];
    }

    /**
     * Runs $fn in the name of the user who caused the event, as if it ran in their request; the
     * signed-in user before (none, in the cron command) is back afterwards.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public function runAs(WorkflowPendingRun $run, callable $fn): mixed
    {
        $user = $run->getTriggeredBy();
        $previous = $this->tokenStorage->getToken();
        if (null !== $user) {
            $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        try {
            return $fn();
        } finally {
            $this->tokenStorage->setToken($previous);
        }
    }

    /**
     * Cancelled by hand: the run is dropped and the log says so. False when it ran or was
     * cancelled meanwhile.
     */
    public function cancel(WorkflowPendingRun $run): bool
    {
        $entity = $this->entityOf($run);
        $workflow = $run->getWorkflow();
        if (!$this->claim($run)) {
            return false;
        }
        if (null !== $entity) {
            $user = $this->security->getUser();
            $this->logService->logSkipped($workflow, $entity, $this->translator->trans('workflow.log.delayed_cancelled', [
                '%user%' => $user instanceof User ? trim($user->getFirstname().' '.$user->getLastname()) : '–',
            ]));
        }

        return true;
    }

    private function pack(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->pack($item), $value);
        }
        if (is_object($value)) {
            if ($this->em->getMetadataFactory()->isTransient($value::class)) {
                return null;
            }
            $metadata = $this->em->getClassMetadata($value::class);
            $id = $metadata->getIdentifierValues($value);

            return 1 === count($id) ? [self::REFERENCE => $metadata->getName(), 'id' => reset($id)] : null;
        }

        return is_scalar($value) ? $value : null;
    }

    private function unpack(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value[self::REFERENCE]) && is_string($value[self::REFERENCE]) && class_exists($value[self::REFERENCE])) {
            return $this->em->find($value[self::REFERENCE], $value['id'] ?? 0);
        }

        $unpacked = [];
        foreach ($value as $key => $item) {
            $item = $this->unpack($item);
            // A deleted entity drops out of a list (e.g. a room of the booking), but keeps its
            // key elsewhere, as null
            if (null === $item && array_is_list($value)) {
                continue;
            }
            $unpacked[$key] = $item;
        }

        return array_is_list($value) ? array_values($unpacked) : $unpacked;
    }
}
