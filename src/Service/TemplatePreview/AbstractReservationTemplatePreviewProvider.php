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

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\InvoiceAppartment;
use App\Entity\InvoicePosition;
use App\Entity\Reservation;
use App\Entity\ReservationStatus;
use App\Entity\Subsidiary;
use App\Entity\Template;
use App\Interfaces\ITemplatePreviewProvider;
use App\Service\ReservationService;
use Doctrine\ORM\EntityManagerInterface;

// apartmentPositions, apartmentModifierPositions and miscPositions are unsaved invoice positions
// built by ReservationService::getTotalPricesForTemplate().

/**
 * Base implementation for reservation-based template previews.
 */
abstract class AbstractReservationTemplatePreviewProvider implements ITemplatePreviewProvider
{
    public function __construct(
        protected EntityManagerInterface $em,
        protected ReservationService $reservationService
    ) {
    }

    /**
     * Return the template type name this provider supports.
     */
    abstract protected function getSupportedTemplateType(): string;

    public function supportsPreview(Template $template): bool
    {
        $typeName = $template->getTemplateType()?->getName();

        return $typeName === $this->getSupportedTemplateType();
    }

    public function getPreviewContextDefinition(): array
    {
        return [
            [
                'name' => 'reservationIds',
                'type' => 'text',
                'label' => 'templates.preview.reservation',
                'placeholder' => 'templates.preview.reservation.placeholder',
                'help' => 'templates.preview.reservation.help',
            ],
        ];
    }

    public function buildSampleContext(): array
    {
        $reservation = $this->em->getRepository(Reservation::class)->findOneBy([], ['id' => 'DESC']);
        if ($reservation instanceof Reservation) {
            return ['reservationIds' => (string) $reservation->getId()];
        }

        return [];
    }

    public function buildPreviewRenderParams(Template $template, array $ctx): array
    {
        $ids = $this->normalizeIds($ctx['reservationIds'] ?? null);
        if (!empty($ids)) {
            $params = $this->buildRenderParams($template, $ids);
            if (!empty($params)) {
                return $params;
            }
            $ctx['_previewWarning'] = 'templates.preview.reservation.notfound';
            $ctx['_previewWarningVars'] = ['%value%' => implode(', ', $ids)];
        }

        return $this->buildSampleParams($ctx);
    }

    public function buildRenderParams(Template $template, mixed $input): array
    {
        $reservations = $this->resolveReservations($input);
        if (empty($reservations)) {
            return [];
        }

        return $this->reservationService->buildTemplateRenderParams($template, $reservations);
    }

    public function getAvailableSnippets(): array
    {
        return [
            [
                'id' => 'reservation.check_in_times',
                'label' => 'templates.editor.check_in_times',
                'description' => 'templates.editor.check_in_times.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<p data-if=\"check_in_times(reservation1.appartment.object)\">[[ check_in_times(reservation1.appartment.object) ]]</p>\n<p data-if=\"reservation1.appartment.object.checkInNote\">[[ reservation1.appartment.object|localized('checkInNote') ]]</p>",
            ],
            [
                'id' => 'reservation.guest_checkin_link',
                'label' => 'templates.editor.guest_checkin_link',
                'description' => 'templates.editor.guest_checkin_link.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<p data-if=\"guest_checkin_url(reservation1)\"><a href=\"[[ guest_checkin_url(reservation1) ]]\">{{ 'guest_checkin.template.link_text'|trans }}</a></p>",
            ],
            [
                'id' => 'reservation.opening_hours',
                'label' => 'templates.editor.opening_hours',
                'description' => 'templates.editor.opening_hours.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<p data-if=\"opening_hours(reservation1.appartment.object)\">{{ 'object.opening_hours'|trans }}: [[ opening_hours(reservation1.appartment.object) ]]</p>\n<p data-if=\"reservation1.appartment.object.openingHoursNote\">[[ reservation1.appartment.object.openingHoursNote ]]</p>",
            ],
            [
                'id' => 'reservation.booker.salutation',
                'label' => 'customer.salutation',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                // In the language of the template, so a language variant greets in its language.
                'content' => '[[ reservation1.booker.salutation|salutation_label ]]',
            ],
            [
                'id' => 'reservation.booker.lastname',
                'label' => 'customer.lastname',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ reservation1.booker.lastname ]]',
            ],
            [
                'id' => 'reservation.booker.firstname',
                'label' => 'customer.firstname',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ reservation1.booker.firstname ]]',
            ],
            [
                'id' => 'reservation.booker.birthday',
                'label' => 'customer.birthday',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => "[[ reservation1.booker.birthday|date('d.m.Y') ]]",
            ],
            [
                'id' => 'reservation.address.company',
                'label' => 'templates.editor.company',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ address.company ]]',
            ],
            [
                'id' => 'reservation.address.address',
                'label' => 'templates.editor.address',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ address.address ]]',
            ],
            [
                'id' => 'reservation.address.zip',
                'label' => 'templates.editor.zip',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ address.zip ]]',
            ],
            [
                'id' => 'reservation.address.city',
                'label' => 'templates.editor.city',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ address.city ]]',
            ],
            [
                'id' => 'reservation.address.phone',
                'label' => 'templates.editor.phone',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'simple',
                'content' => '[[ address.phone ]]',
            ],
            [
                'id' => 'reservation.price.total',
                'label' => 'templates.editor.price.total',
                'description' => 'templates.editor.reservation.price.total.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ sumApartment ]] €',
            ],
            [
                'id' => 'reservation.price.misc',
                'label' => 'templates.editor.misc.total',
                'description' => 'templates.editor.misc.total.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ sumMisc ]] €',
            ],
            [
                'id' => 'reservation.price.sum',
                'label' => 'templates.editor.price.sum',
                'description' => 'templates.editor.price.sum.desc',
                'group' => 'templates.editor.group.totals',
                'complexity' => 'simple',
                'content' => '[[ totalPrice ]] €',
            ],
            [
                'id' => 'reservation.apartment_positions.row',
                'label' => 'templates.editor.appartment.positions',
                'description' => 'templates.editor.reservation.appartment_positions.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\">\n  <tbody>\n    <tr>\n      <th>{{ 'reservation.startdate'|trans }}</th>\n      <th>{{ 'reservation.enddate'|trans }}</th>\n      <th>{{ 'reservation.appartment.name'|trans }}</th>\n      <th>{{ 'reservation.persons'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'reservation.price'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"apartmentPositions\" data-repeat-as=\"position\">\n      <td>[[ position.startDate|date('d.m.Y') ]]</td>\n      <td>[[ position.visibleEndDate|date('d.m.Y') ]]</td>\n      <td>[[ position.description ]]</td>\n      <td>[[ position.persons ]]</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n    <tr data-repeat=\"apartmentModifierPositions\" data-repeat-as=\"position\">\n      <td colspan=\"4\">[[ position.description ]]</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n    <tr>\n      <td colspan=\"5\" style=\"text-align: right;\">[[ sumApartment ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                // A table like the one of the rooms; without further services it is left out
                'id' => 'reservation.misc_positions.table',
                'label' => 'templates.editor.misc.positions',
                'description' => 'templates.editor.reservation.misc_positions.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<table style=\"width: 100%;\" data-if=\"miscPositions\">\n  <tbody>\n    <tr>\n      <th>{{ 'invoice.position.service'|trans }}</th>\n      <th>{{ 'invoice.position.amount'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'invoice.price.single'|trans }}</th>\n      <th style=\"text-align: right;\">{{ 'reservation.price'|trans }}</th>\n    </tr>\n    <tr data-repeat=\"miscPositions\" data-repeat-as=\"position\">\n      <td>[[ position.description ]]</td>\n      <td>[[ position.amount ]]</td>\n      <td style=\"text-align: right;\">[[ position.priceFormated ]] €</td>\n      <td style=\"text-align: right;\">[[ position.totalPrice ]] €</td>\n    </tr>\n    <tr>\n      <td colspan=\"4\" style=\"text-align: right;\">[[ sumMisc ]] €</td>\n    </tr>\n  </tbody>\n</table>",
            ],
            [
                // Starts with the name the early booking rule is suggested with
                'id' => 'reservation.price_rule_text',
                'label' => 'templates.editor.reservation.price_rule_text',
                'description' => 'templates.editor.reservation.price_rule_text.desc',
                'group' => 'templates.editor.group.reservation',
                'complexity' => 'easy',
                'content' => "<p data-if=\"'{{ 'price_rules.template.early_bird'|trans }}' in appliedPriceRuleNames\">{{ 'templates.editor.reservation.price_rule_text.sample'|trans }}</p>",
            ],
        ];
    }

    public function getRenderParamsSchema(): array
    {
        return [
            'reservation1' => ['class' => Reservation::class],
            'address' => ['class' => CustomerAddresses::class],
            'reservations' => ['class' => Reservation::class, 'collection' => true],
            'sumApartment' => ['type' => 'scalar'],
            'sumMisc' => ['type' => 'scalar'],
            'totalPrice' => ['type' => 'scalar'],
            'sumApartmentRaw' => ['type' => 'scalar'],
            'sumMiscRaw' => ['type' => 'scalar'],
            'totalPriceRaw' => ['type' => 'scalar'],
            'apartmentPositions' => ['class' => InvoiceAppartment::class, 'collection' => true],
            'apartmentModifierPositions' => ['class' => InvoicePosition::class, 'collection' => true],
            'miscPositions' => ['class' => InvoicePosition::class, 'collection' => true],
            'appliedPriceRuleNames' => ['type' => 'array'],
        ];
    }

    /**
     * Normalize comma-separated reservation ids.
     *
     * @return int[]
     */
    protected function normalizeIds(mixed $raw): array
    {
        if (is_array($raw)) {
            $values = $raw;
        } elseif (is_string($raw)) {
            $values = array_filter(array_map('trim', explode(',', $raw)));
        } else {
            $values = [];
        }

        $ids = [];
        foreach ($values as $value) {
            if (is_numeric($value)) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Resolve reservation entities from mixed render input.
     *
     * @return array<int, Reservation>
     */
    protected function resolveReservations(mixed $input): array
    {
        if ($input instanceof Reservation) {
            return [$input];
        }

        if (is_array($input)) {
            $allReservations = !empty($input)
                && array_reduce($input, static fn (bool $carry, mixed $item) => $carry && $item instanceof Reservation, true);
            if ($allReservations) {
                return $input;
            }
        }

        $ids = $this->normalizeIds($input);
        if (empty($ids)) {
            return [];
        }

        return $this->em->getRepository(Reservation::class)->findBy(['id' => $ids]);
    }

    /**
     * Build a minimal sample payload for reservation templates.
     *
     * @param array<string, mixed> $ctx
     *
     * @return array<string, mixed>
     */
    protected function buildSampleParams(array $ctx = []): array
    {
        $customer = new Customer();
        $customer->setSalutation('Herr');
        $customer->setFirstname('Max');
        $customer->setLastname('Mustermann');

        $address = new CustomerAddresses();
        $address->setType('private');
        $address->setAddress('Musterstraße 1');
        $address->setZip('12345');
        $address->setCity('Musterstadt');
        $address->setCountry('DE');
        $address->setEmail('max@example.com');
        $address->setPhone('+49 30 123456');

        $subsidiary = new Subsidiary();
        $subsidiary->setName('Musterpension');
        $subsidiary->setDescription('Haupthaus');
        $subsidiary->setOpeningHours([
            1 => [['08:00', '12:00'], ['16:00', '19:00']],
            2 => [['08:00', '12:00'], ['16:00', '19:00']],
            3 => [['08:00', '12:00'], ['16:00', '19:00']],
            4 => [['08:00', '12:00'], ['16:00', '19:00']],
            5 => [['08:00', '12:00'], ['16:00', '19:00']],
        ]);
        $subsidiary->setOpeningHoursNote('Außerhalb dieser Zeiten nach Vereinbarung');

        $appartment = new Appartment();
        $appartment->setNumber('1');
        $appartment->setDescription('Doppelzimmer');
        $appartment->setBedsMax(2);
        $appartment->setObject($subsidiary);

        $status = new ReservationStatus();
        $status->setName('Bestätigt');
        $status->setColor('#4caf50');
        $status->setContrastColor('#ffffff');

        $reservation = new Reservation();
        $reservation->setStartDate(new \DateTime('today'));
        $reservation->setEndDate(new \DateTime('today +3 days'));
        $reservation->setPersons(2);
        $reservation->setBooker($customer);
        $reservation->setAppartment($appartment);
        $reservation->setReservationStatus($status);

        $params = [
            'reservation1' => $reservation,
            'address' => $address,
            'reservations' => [$reservation],
            'sumApartmentRaw' => 360.0,
            'sumMiscRaw' => 40.0,
            'totalPriceRaw' => 400.0,
            'sumApartment' => number_format(360.0, 2, ',', '.'),
            'sumMisc' => number_format(40.0, 2, ',', '.'),
            'totalPrice' => number_format(400.0, 2, ',', '.'),
            'apartmentPositions' => [],
            'apartmentModifierPositions' => [],
            'miscPositions' => [],
            'appliedPriceRuleNames' => [],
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
    protected function appendPreviewMeta(array $params, array $ctx): array
    {
        if (!empty($ctx['_previewWarning'])) {
            $params['_previewWarning'] = $ctx['_previewWarning'];
            $params['_previewWarningVars'] = $ctx['_previewWarningVars'] ?? [];
        }

        return $params;
    }
}
