<?php

declare(strict_types=1);

/*
 * This file is part of the guesthouse administration package.
 *
 * (c) Alexander Elchlepp <info@fewohbee.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Service\TemplatePreview;

use App\Entity\Invoice;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Interfaces\ITemplatePreviewProvider;
use App\Service\InvoiceService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Preview provider for invoice PDF templates.
 */
class InvoiceTemplatePreviewProvider implements ITemplatePreviewProvider
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoiceService
    ) {
    }

    public function supportsPreview(Template $template): bool
    {
        return 'TEMPLATE_INVOICE_PDF' === $template->getTemplateType()?->getName();
    }

    public function getPreviewContextDefinition(): array
    {
        return [
            [
                'name' => 'invoiceNumber',
                'type' => 'text',
                'label' => 'templates.preview.invoice.number',
                'placeholder' => 'templates.preview.invoice.number.placeholder',
                'help' => 'templates.preview.invoice.number.help',
            ],
        ];
    }

    public function buildSampleContext(): array
    {
        $invoice = $this->em->getRepository(Invoice::class)->findOneBy([], ['id' => 'DESC']);
        if ($invoice instanceof Invoice) {
            return ['invoiceNumber' => (string) $invoice->getNumber()];
        }

        return [];
    }

    public function buildPreviewRenderParams(Template $template, array $ctx): array
    {
        $invoiceNumber = $ctx['invoiceNumber'] ?? null;
        if (is_string($invoiceNumber) && '' !== trim($invoiceNumber)) {
            $invoiceNumber = trim($invoiceNumber);
            $params = $this->buildRenderParams($template, $invoiceNumber);
            if (!empty($params)) {
                return $params;
            }
            $ctx['_previewWarning'] = 'templates.preview.invoice.notfound';
            $ctx['_previewWarningVars'] = ['%value%' => $invoiceNumber];
        }

        return $this->buildSampleParams($ctx);
    }

    public function buildRenderParams(Template $template, mixed $input): array
    {
        $invoice = null;
        if ($input instanceof Invoice) {
            $invoice = $input;
        } elseif (is_string($input) && '' !== trim($input)) {
            $value = trim($input);
            $invoice = $this->em->getRepository(Invoice::class)->findOneBy(['number' => $value]);
            if (!$invoice instanceof Invoice && is_numeric($value)) {
                $invoice = $this->em->getRepository(Invoice::class)->find((int) $value);
            }
        } elseif (is_numeric($input)) {
            $invoice = $this->em->getRepository(Invoice::class)->find((int) $input);
        }

        if (!$invoice instanceof Invoice) {
            return [];
        }

        return $this->invoiceService->buildTemplateRenderParams($template, $invoice);
    }

    public function getRenderParamsSchema(): array
    {
        return [
            'invoice' => ['class' => Invoice::class],
            'vats' => ['type' => 'array'],
            'brutto' => ['type' => 'scalar'],
            'netto' => ['type' => 'scalar'],
            'bruttoFormated' => ['type' => 'scalar'],
            'nettoFormated' => ['type' => 'scalar'],
            'periods' => ['type' => 'array'],
            'numbers' => ['type' => 'array'],
            'appartmentTotal' => ['type' => 'scalar'],
            'miscTotal' => ['type' => 'scalar'],
            // Null when the invoice's branch has no payment period configured.
            'paymentDueDate' => ['type' => 'date', 'nullable' => true],
            'originName' => ['type' => 'scalar'],
            'originCommission' => ['type' => 'scalar'],
            'originCommissionFormated' => ['type' => 'scalar'],
            'originPaymentFee' => ['type' => 'scalar'],
            'originPaymentFeeFormated' => ['type' => 'scalar'],
        ];
    }

    public function getAvailableSnippets(): array
    {
        return [
            [
                'id' => 'invoice.number',
                'label' => 'templates.editor.invoice.number',
                'description' => 'templates.editor.invoice.number.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.number ]]',
            ],
            [
                'id' => 'invoice.date',
                'label' => 'templates.editor.invoice.date',
                'description' => 'templates.editor.invoice.date.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => "[[ invoice.date|date('d.m.Y') ]]",
            ],
            [
                'id' => 'invoice.salutation',
                'label' => 'customer.salutation',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                // In the language of the template, so a language variant greets in its language.
                'content' => '[[ invoice.salutation|salutation_label ]]',
            ],
            [
                'id' => 'invoice.firstname',
                'label' => 'templates.editor.firstname',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.firstname ]]',
            ],
            [
                'id' => 'invoice.lastname',
                'label' => 'templates.editor.lastname',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.lastname ]]',
            ],
            [
                'id' => 'invoice.company',
                'label' => 'templates.editor.company',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.company ]]',
            ],
            [
                'id' => 'invoice.address',
                'label' => 'templates.editor.address',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.address ]]',
            ],
            [
                'id' => 'invoice.zip',
                'label' => 'templates.editor.zip',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.zip ]]',
            ],
            [
                'id' => 'invoice.city',
                'label' => 'templates.editor.city',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.city ]]',
            ],
            [
                'id' => 'invoice.remarks',
                'label' => 'templates.editor.remarks',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '[[ invoice.remark|nl2br ]]',
            ],
            [
                'id' => 'invoice.total.appartment',
                'label' => 'templates.editor.price.total',
                'description' => 'templates.editor.price.total.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ appartmentTotal ]]',
            ],
            [
                'id' => 'invoice.total.misc',
                'label' => 'templates.editor.misc.total',
                'description' => 'templates.editor.misc.total.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ miscTotal ]]',
            ],
            [
                'id' => 'invoice.total.netto',
                'label' => 'templates.editor.netto',
                'description' => 'templates.editor.netto.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ nettoFormated ]]',
            ],
            [
                'id' => 'invoice.total.brutto',
                'label' => 'templates.editor.brutto',
                'description' => 'templates.editor.brutto.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ bruttoFormated ]]',
            ],
            [
                'id' => 'invoice.vat',
                'label' => 'templates.editor.vat',
                'description' => 'templates.editor.vat.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<table border=\"0\">\n  <tbody>\n    <tr data-repeat=\"vats\" data-repeat-key=\"key\" data-repeat-as=\"value\">\n      <td style=\"text-align: right;\">[[ key ]] %</td>\n      <td style=\"text-align: right;\">[[ value.nettoFormated ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                'id' => 'invoice.appartment.positions',
                'label' => 'templates.editor.appartment.positions',
                'description' => 'templates.editor.appartment.positions.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\">\n  <tbody>\n    <tr>\n      <th>{{ 'invoice.position.appartment'|trans }}</th>\n      <th>{{ 'invoice.position.stays'|trans }}</th>\n      <th>{{ 'invoice.price.single'|trans }}</th>\n      <th>{{ 'invoice.vat'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'invoice.price.total'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"invoice.appartments\" data-repeat-as=\"appartment\">\n      <td>[[ appartment.description ]] ({{ 'invoice.appartment.position.persons'|trans }}: [[ appartment.persons ]])<br />[[ appartment.startDate|date('d.m.Y') ]] - [[ appartment.visibleEndDate|date('d.m.Y') ]]</td>\n      <td>[[ appartment.amount ]]</td>\n      <td>[[ appartment.priceFormated ]] €</td>\n      <td>[[ appartment.vat ]]</td>\n      <td style=\"text-align: right;\">[[ appartment.totalPrice ]] €</td>\n    </tr>\n    <tr>\n      <td colspan=\"5\" style=\"text-align: right;\">[[ appartmentTotal ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                'id' => 'invoice.misc.positions',
                'label' => 'templates.editor.misc.positions',
                'description' => 'templates.editor.misc.positions.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\">\n  <tbody>\n    <tr>\n      <th>{{ 'invoice.position.additional'|trans }}</th>\n      <th>{{ 'invoice.position.amount'|trans }}</th>\n      <th>{{ 'invoice.price.single'|trans }}</th>\n      <th>{{ 'invoice.vat'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'invoice.price.total'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"invoice.positions|filter(p => p.positionGroup != 'tourist_tax' and p.positionGroup != 'apartment_modifier')\" data-repeat-as=\"position\">\n      <td>[[ position.description ]]</td>\n      <td>[[ position.amount ]]</td>\n      <td>[[ position.priceFormated ]] €</td>\n      <td>[[ position.vat ]]</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                'id' => 'invoice.apartment_modifier.positions',
                'label' => 'templates.editor.apartment_modifier.positions',
                'description' => 'templates.editor.apartment_modifier.positions.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\" data-if=\"invoice.positions|filter(p => p.positionGroup == 'apartment_modifier')|length > 0\">\n  <tbody>\n    <tr>\n      <th>{{ 'invoice.apartment_modifier.heading'|trans }}</th>\n      <th>{{ 'invoice.position.amount'|trans }}</th>\n      <th>{{ 'invoice.price.single'|trans }}</th>\n      <th>{{ 'invoice.vat'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'invoice.price.total'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"invoice.positions|filter(p => p.positionGroup == 'apartment_modifier')\" data-repeat-as=\"position\">\n      <td>[[ position.description ]]</td>\n      <td>[[ position.amount ]]</td>\n      <td>[[ position.priceFormated ]] €</td>\n      <td>[[ position.vat ]]</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                'id' => 'invoice.tourist_tax.positions',
                'label' => 'templates.editor.tourist_tax.positions',
                'description' => 'templates.editor.tourist_tax.positions.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\" data-if=\"invoice.positions|filter(p => p.positionGroup == 'tourist_tax')|length > 0\">\n  <tbody>\n    <tr>\n      <th>{{ 'invoice.tourist_tax.heading'|trans }}</th>\n      <th>{{ 'invoice.position.amount'|trans }}</th>\n      <th>{{ 'invoice.price.single'|trans }}</th>\n      <th>{{ 'invoice.vat'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'invoice.price.total'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"invoice.positions|filter(p => p.positionGroup == 'tourist_tax')\" data-repeat-as=\"position\">\n      <td>[[ position.description ]]</td>\n      <td>[[ position.amount ]]</td>\n      <td>[[ position.priceFormated ]] €</td>\n      <td>[[ position.vat ]]</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                'id' => 'invoice.check_in_times',
                'label' => 'templates.editor.check_in_times',
                'description' => 'templates.editor.check_in_times.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<p data-if=\"check_in_times(invoice.subsidiary)\">[[ check_in_times(invoice.subsidiary) ]]</p>\n<p data-if=\"invoice.subsidiary.checkInNote\">[[ invoice.subsidiary.checkInNote ]]</p>",
            ],
            [
                'id' => 'invoice.opening_hours',
                'label' => 'templates.editor.opening_hours',
                'description' => 'templates.editor.opening_hours.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<p data-if=\"opening_hours(invoice.subsidiary)\">{{ 'object.opening_hours'|trans }}: [[ opening_hours(invoice.subsidiary) ]]</p>\n<p data-if=\"invoice.subsidiary.openingHoursNote\">[[ invoice.subsidiary.openingHoursNote ]]</p>",
            ],
            [
                'id' => 'invoice.payment_qr',
                'label' => 'templates.editor.payment_qr',
                'description' => 'templates.editor.payment_qr.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => '<div data-if="payment_qr(invoice)"><img src="[[ payment_qr(invoice, 300) ]]" alt="" width="30mm"></div>',
            ],
            [
                'id' => 'invoice.payment_due_date',
                'label' => 'templates.editor.payment_due_date',
                'description' => 'templates.editor.payment_due_date.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'easy',
                'content' => "<p data-if=\"paymentDueDate\">{{ 'invoice.payment_due_date'|trans }}: [[ paymentDueDate|date('d.m.Y') ]]</p>",
            ],
            [
                'id' => 'invoice.origin_name',
                'label' => 'templates.editor.origin_name',
                'description' => 'templates.editor.origin_name.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '<span data-if="originName">[[ originName ]]</span>',
            ],
            [
                'id' => 'invoice.origin_commission',
                'label' => 'templates.editor.origin_commission',
                'description' => 'templates.editor.origin_commission.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '<span data-if="originCommission">[[ originCommissionFormated ]] €</span>',
            ],
            [
                'id' => 'invoice.origin_payment_fee',
                'label' => 'templates.editor.origin_payment_fee',
                'description' => 'templates.editor.origin_payment_fee.desc',
                'group' => 'templates.editor.group.invoice',
                'complexity' => 'simple',
                'content' => '<span data-if="originPaymentFee">[[ originPaymentFeeFormated ]] €</span>',
            ],
            [
                'id' => 'pdf.header',
                'label' => 'templates.preview.snippet.pdf_header',
                'description' => 'templates.preview.snippet.pdf_header.desc',
                'group' => 'templates.editor.group.pdf',
                'complexity' => 'simple',
                'content' => '<div class="header"><p>Header</p></div>',
            ],
            [
                'id' => 'pdf.footer',
                'label' => 'templates.preview.snippet.pdf_footer',
                'description' => 'templates.editor.footer.desc',
                'group' => 'templates.editor.group.pdf',
                'complexity' => 'simple',
                'content' => '<div class="footer"><p>Footer</p></div>',
            ],
        ];
    }

    /**
     * Build a minimal sample payload for invoice previews.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function buildSampleParams(array $ctx = []): array
    {
        $invoice = new Invoice();
        $invoice->setNumber('2026-0001');
        $invoice->setDate(new \DateTime('today'));
        $invoice->setSalutation('Herr');
        $invoice->setFirstname('Max');
        $invoice->setLastname('Mustermann');
        $invoice->setCompany('Muster GmbH');
        $invoice->setAddress('Musterstraße 1');
        $invoice->setZip('12345');
        $invoice->setCity('Musterstadt');
        $invoice->setRemark('Vielen Dank für Ihren Aufenthalt.');

        // Invoice::$subsidiary is auto-exposed to the template editor, so the preview needs
        // a sample branch — otherwise [[ invoice.subsidiary.name ]] renders blank.
        $subsidiary = new Subsidiary();
        $subsidiary->setName('Haupthaus');
        $subsidiary->setDescription('Musterstadt');
        $invoice->setSubsidiary($subsidiary);

        $appartment = new InvoiceAppartment();
        $appartment->setNumber('1');
        $appartment->setDescription('Doppelzimmer');
        $appartment->setBeds(2);
        $appartment->setPersons(2);
        $appartment->setStartDate(new \DateTime('today'));
        $appartment->setEndDate(new \DateTime('today +3 days'));
        $appartment->setPrice(120.0);
        $appartment->setVat(7.0);
        $invoice->addAppartment($appartment);

        $position = new InvoicePosition();
        $position->setDescription('Frühstück');
        $position->setAmount(2);
        $position->setPrice(12.5);
        $position->setVat(7.0);
        $invoice->addPosition($position);

        $vats = [];
        $brutto = 0.0;
        $netto = 0.0;
        $appartmentTotal = 0.0;
        $miscTotal = 0.0;
        $this->invoiceService->calculateSums(
            new ArrayCollection($invoice->getAppartments()->toArray()),
            new ArrayCollection($invoice->getPositions()->toArray()),
            $vats,
            $brutto,
            $netto,
            $appartmentTotal,
            $miscTotal
        );

        $periods = $this->invoiceService->getUniqueReservationPeriods($invoice);
        $numbers = $this->invoiceService->getUniqueAppartmentsNumber($invoice);

        // Sample surcharges so a template using the origin placeholders renders
        // in the preview; a real invoice fills these from its reservation origin.
        $sampleCommission = round($brutto * 12.0 / 100.0, 2);
        $samplePaymentFee = round($brutto * 1.4 / 100.0, 2);

        $params = [
            'invoice' => $invoice,
            'vats' => $vats,
            'brutto' => $brutto,
            'netto' => $netto,
            'bruttoFormated' => number_format($brutto, 2, ',', '.'),
            'nettoFormated' => number_format($brutto - $netto, 2, ',', '.'),
            'periods' => $periods,
            'numbers' => $numbers,
            'appartmentTotal' => number_format($appartmentTotal, 2, ',', '.'),
            'miscTotal' => number_format($miscTotal, 2, ',', '.'),
            // A sample invoice has no issuer behind it, so the preview shows what a
            // ten-day period would look like rather than leaving the line empty.
            'paymentDueDate' => new \DateTimeImmutable('today')->modify('+10 days'),
            'originName' => 'Booking.com',
            'originCommission' => $sampleCommission,
            'originCommissionFormated' => number_format($sampleCommission, 2, ',', '.'),
            'originPaymentFee' => $samplePaymentFee,
            'originPaymentFeeFormated' => number_format($samplePaymentFee, 2, ',', '.'),
        ];

        return $this->appendPreviewMeta($params, $ctx);
    }

    /**
     * Append preview metadata such as warnings to the template params.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $ctx
     *
     * @return array<string, mixed>
     */
    private function appendPreviewMeta(array $params, array $ctx): array
    {
        if (!empty($ctx['_previewWarning'])) {
            $params['_previewWarning'] = $ctx['_previewWarning'];
            $params['_previewWarningVars'] = $ctx['_previewWarningVars'] ?? [];
        }

        return $params;
    }
}
