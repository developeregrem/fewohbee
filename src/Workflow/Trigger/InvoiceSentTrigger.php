<?php

declare(strict_types=1);

namespace App\Workflow\Trigger;

use App\Entity\Invoice;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fires once per invoice when it went out by mail as attachment: written in the mail editor
 * (sent from the invoice, from the conversations of its reservation or attached by hand) or
 * sent by an automation.
 */
class InvoiceSentTrigger implements WorkflowTriggerInterface
{
    public const TYPE = 'invoice.sent';

    public function getType(): string
    {
        return self::TYPE;
    }

    public function getLabelKey(): string
    {
        return 'workflow.trigger.invoice_sent';
    }

    public function getGroup(): WorkflowTriggerGroup
    {
        return WorkflowTriggerGroup::INVOICES;
    }

    public function getEntityClass(): ?string
    {
        return Invoice::class;
    }

    /** @return array{} */
    public function getConfigSchema(): array
    {
        return [];
    }

    public function isEventDriven(): bool
    {
        return true;
    }

    /**
     * The newest invoices: whether one went out is not stored with it.
     *
     * @param array<string, mixed> $config
     *
     * @return list<Invoice>
     */
    public function findPreviewEntities(EntityManagerInterface $em, array $config, int $limit = 20): array
    {
        /** @var list<Invoice> $invoices */
        $invoices = $em->getRepository(Invoice::class)->createQueryBuilder('i')
            ->orderBy('i.date', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $invoices;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return int[]
     */
    public function findMatchingIds(EntityManagerInterface $em, array $config, int $limit = 500): array
    {
        return [];
    }
}
