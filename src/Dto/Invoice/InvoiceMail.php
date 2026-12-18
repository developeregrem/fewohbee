<?php

declare(strict_types=1);

namespace App\Dto\Invoice;

use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\Template;

/**
 * An invoice mail prepared for the mail editor: the default invoice mail template in the
 * booker's language, the invoice it is written about, the rooms it is recorded for and the
 * invoices already stored as file correspondences.
 */
final readonly class InvoiceMail
{
    /**
     * @param Reservation[]         $reservations  the rooms of the invoices, the one it was opened from first
     * @param list<array<int, int>> $attachmentIds per invoice the file correspondence of each
     *                                             reservation, keyed by reservation ID, as the
     *                                             session key templateAttachmentIds holds them
     * @param array<int, int>       $invoiceIds    the invoice of each file correspondence, by its ID
     * @param list<string>          $warnings      invoices left out, with the reason
     */
    public function __construct(
        public Template $emailTemplate,
        public Invoice $invoice,
        public array $reservations,
        public array $attachmentIds,
        public array $invoiceIds,
        public array $warnings,
    ) {
    }
}
