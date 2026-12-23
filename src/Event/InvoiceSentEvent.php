<?php

declare(strict_types=1);

namespace App\Event;

use App\Entity\Invoice;

/**
 * An invoice went out by mail as attachment: from the mail editor or by an automation.
 */
class InvoiceSentEvent
{
    public function __construct(
        public readonly Invoice $invoice,
    ) {
    }
}
