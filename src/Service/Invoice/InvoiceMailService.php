<?php

declare(strict_types=1);

namespace App\Service\Invoice;

use App\Dto\Invoice\InvoiceMail;
use App\Entity\Enum\InvoiceStatus;
use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\Template;
use App\Event\InvoiceSentEvent;
use App\Workflow\Attachment\WorkflowAttachmentResolver;
use App\Workflow\WorkflowSkippedException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Invoices sent from the mail editor: opened from an invoice or from the conversations of its
 * reservation, the mail is prefilled with the default invoice mail template, the invoice's
 * address and the invoices as attachments, and the user reviews and sends it like any other
 * conversation. Whichever way an invoice was attached, once the mail went out
 * InvoiceSentEvent lets automations follow up.
 */
final class InvoiceMailService
{
    /** The invoice the mail is written about, and whether the editor returns to it */
    private const SESSION_CONTEXT = 'invoiceMail';
    /** The invoice of each file correspondence attached to the mail being written */
    private const SESSION_ATTACHED_INVOICES = 'templateAttachmentInvoiceIds';

    public function __construct(
        private readonly WorkflowAttachmentResolver $attachmentResolver,
        private readonly EntityManagerInterface $em,
        private readonly RequestStack $requestStack,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * The invoice mail template marked as default; null switches sending invoices from the
     * invoice and the conversations off.
     */
    public function emailTemplate(): ?Template
    {
        foreach ($this->em->getRepository(Template::class)->loadByTypeName(['TEMPLATE_INVOICE_EMAIL'], false) ?? [] as $template) {
            if ($template->getIsDefault()) {
                return $template;
            }
        }

        return null;
    }

    /**
     * The invoices of the reservation that are not cancelled, newest first.
     *
     * @return list<Invoice>
     */
    public function invoicesOf(Reservation $reservation): array
    {
        $invoices = array_values(array_filter(
            $reservation->getInvoices()->toArray(),
            static fn (Invoice $invoice): bool => InvoiceStatus::CANCELED !== InvoiceStatus::fromStatus($invoice->getStatus()),
        ));
        usort($invoices, static fn (Invoice $a, Invoice $b): int => [$b->getDate(), $b->getId()] <=> [$a->getDate(), $a->getId()]);

        return $invoices;
    }

    /**
     * Whether the mail can be opened: a default template is set and there is an invoice to
     * send, one that is not cancelled and belongs to a reservation, where the mail is recorded.
     */
    public function canSend(Reservation|Invoice $subject): bool
    {
        if (null === $this->emailTemplate()) {
            return false;
        }

        return $subject instanceof Reservation
            ? [] !== $this->invoicesOf($subject)
            : InvoiceStatus::CANCELED !== InvoiceStatus::fromStatus($subject->getStatus()) && !$subject->getReservations()->isEmpty();
    }

    /**
     * Picks the template in the booker's language and stores the invoices as file
     * correspondences of every room they are for, as attaching them by hand in the editor
     * does: from an invoice just that one, from a reservation all of its invoices that are not
     * cancelled. The mail is written about the invoice, or the newest one. An invoice that does
     * not render is left out and reported in the warnings.
     *
     * Returns null when canSend() says no.
     *
     * @throws WorkflowSkippedException when the invoices together are too large to send
     */
    public function prepare(Reservation|Invoice $subject): ?InvoiceMail
    {
        $template = $this->emailTemplate();
        if (null === $template || !$this->canSend($subject)) {
            return null;
        }

        $invoices = $subject instanceof Invoice ? [$subject] : $this->invoicesOf($subject);
        $reservations = $this->reservationsOf($subject, $invoices);
        $locale = $reservations[0]->getBooker()?->getLocale();
        $resolved = $this->attachmentResolver->resolve(
            [['type' => WorkflowAttachmentResolver::TYPE_INVOICE_PDF]],
            $subject,
            $subject instanceof Reservation ? [$subject] : [],
            WorkflowAttachmentResolver::POLICY_SKIP_MISSING,
            0,
            $locale,
        );

        $attachmentIds = [];
        $invoiceIds = [];
        foreach ($resolved->attachments as $attachment) {
            $files = [];
            foreach ($reservations as $reservation) {
                $file = $this->attachmentResolver->createFileCorrespondence($attachment, $reservation);
                if (null !== $file) {
                    $this->em->persist($file);
                    $files[(int) $reservation->getId()] = $file;
                }
            }
            $this->em->flush();
            if ([] === $files) {
                continue;
            }
            $attachmentIds[] = array_map(static fn ($file): int => (int) $file->getId(), $files);
            foreach ($files as $file) {
                $invoiceIds[(int) $file->getId()] = (int) $attachment->invoice?->getId();
            }
        }

        return new InvoiceMail($template->variantFor($locale), $invoices[0], $reservations, $attachmentIds, array_filter($invoiceIds), $resolved->warnings);
    }

    /**
     * Keeps for the editor what prepare() found. $returnToInvoice: once sent, the dialog
     * shows the invoice again instead of the conversations of the reservation.
     */
    public function open(InvoiceMail $mail, bool $returnToInvoice): void
    {
        $session = $this->requestStack->getSession();
        $session->set(self::SESSION_CONTEXT, ['invoiceId' => $mail->invoice->getId(), 'returnToInvoice' => $returnToInvoice]);
        $session->set(self::SESSION_ATTACHED_INVOICES, $mail->invoiceIds);
    }

    /** The invoice the mail being written is about; null when it was not opened by open(). */
    public function invoice(): ?Invoice
    {
        $id = $this->requestStack->getSession()->get(self::SESSION_CONTEXT)['invoiceId'] ?? null;

        return null !== $id ? $this->em->find(Invoice::class, $id) : null;
    }

    /** Whether the editor returns to the invoice once the mail went out */
    public function returnsToInvoice(): bool
    {
        return (bool) ($this->requestStack->getSession()->get(self::SESSION_CONTEXT)['returnToInvoice'] ?? false);
    }

    /** An invoice attached by hand in the editor, stored as the file correspondence $fileId */
    public function rememberAttachedInvoice(int $fileId, Invoice $invoice): void
    {
        $session = $this->requestStack->getSession();
        $invoiceIds = $session->get(self::SESSION_ATTACHED_INVOICES, []);
        $invoiceIds[$fileId] = (int) $invoice->getId();
        $session->set(self::SESSION_ATTACHED_INVOICES, $invoiceIds);
    }

    /**
     * Call after a mail from the mail editor went out: every invoice still attached to it is
     * announced as sent. An attachment taken off the mail is no longer in $attachmentIds.
     *
     * @param array<array<int, int|string>> $attachmentIds the session key templateAttachmentIds
     */
    public function recordSentFromEditor(array $attachmentIds): void
    {
        $known = $this->requestStack->getSession()->get(self::SESSION_ATTACHED_INVOICES, []);
        $sent = [];
        foreach ($attachmentIds as $files) {
            foreach ($files as $fileId) {
                if (isset($known[(int) $fileId])) {
                    $sent[$known[(int) $fileId]] = true;
                }
            }
        }
        $this->forget();

        foreach (array_keys($sent) as $invoiceId) {
            $invoice = $this->em->find(Invoice::class, $invoiceId);
            if ($invoice instanceof Invoice) {
                $this->eventDispatcher->dispatch(new InvoiceSentEvent($invoice));
            }
        }
    }

    /** A mail is started afresh or went out: nothing of an earlier one is kept. */
    public function forget(): void
    {
        $session = $this->requestStack->getSession();
        $session->remove(self::SESSION_CONTEXT);
        $session->remove(self::SESSION_ATTACHED_INVOICES);
    }

    /**
     * The rooms the mail is recorded for: those of the invoices, the reservation it was opened
     * from first.
     *
     * @param list<Invoice> $invoices
     *
     * @return non-empty-list<Reservation>
     */
    private function reservationsOf(Reservation|Invoice $subject, array $invoices): array
    {
        $reservations = $subject instanceof Reservation ? [(int) $subject->getId() => $subject] : [];
        foreach ($invoices as $invoice) {
            foreach ($invoice->getReservations() as $reservation) {
                $reservations[(int) $reservation->getId()] ??= $reservation;
            }
        }

        /** @var non-empty-list<Reservation> */
        return array_values($reservations);
    }
}
