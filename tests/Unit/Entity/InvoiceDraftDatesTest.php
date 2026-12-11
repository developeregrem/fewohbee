<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Invoice;
use App\Entity\InvoiceAppartment;
use PHPUnit\Framework\TestCase;

final class InvoiceDraftDatesTest extends TestCase
{
    public function testSessionDraftWithMutableDatesCanStillBeRead(): void
    {
        $invoice = new Invoice();
        $position = new InvoiceAppartment();
        $date = new \DateTime('2026-10-25 03:30:00.123456 Europe/Berlin');
        $start = new \DateTime('2026-10-25 Europe/Berlin');
        $end = new \DateTime('2026-10-26 Europe/Berlin');

        // Recreate the values serialized by the previous version of the application.
        new \ReflectionProperty(Invoice::class, 'date')->setValue($invoice, $date);
        new \ReflectionProperty(InvoiceAppartment::class, 'startDate')->setValue($position, $start);
        new \ReflectionProperty(InvoiceAppartment::class, 'endDate')->setValue($position, $end);

        [$restoredInvoice, $restoredPosition] = unserialize(serialize([$invoice, $position]));

        self::assertInstanceOf(Invoice::class, $restoredInvoice);
        self::assertInstanceOf(InvoiceAppartment::class, $restoredPosition);
        self::assertEquals(\DateTimeImmutable::createFromMutable($date), $restoredInvoice->getDate());
        self::assertEquals(\DateTimeImmutable::createFromMutable($start), $restoredPosition->getStartDate());
        self::assertEquals(\DateTimeImmutable::createFromMutable($end), $restoredPosition->getEndDate());
        self::assertSame('Europe/Berlin', $restoredInvoice->getDate()->getTimezone()->getName());
    }
}
