<?php

declare(strict_types=1);

namespace App\Service\GuestCheckIn;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use App\Entity\Enum\GuestCheckInFieldMode;
use App\Entity\GuestCheckInConfig;
use App\Entity\Reservation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;

/**
 * What the stored guest records of a stay still lack: guests not recorded for the booked number
 * of persons, and per guest what the online check-in form asks as required. There are no country
 * rules: the check-in settings are where each house decides what its registration needs, so
 * fields only count with the online check-in on.
 *
 * Like the form, birthday and nationality are asked of every guest, the ID document, address
 * and contact details of the main guest only: the booker when staying, else the first guest.
 */
final class GuestCheckInMissingDataService
{
    public function __construct(
        private readonly GuestCheckInConfigService $configService,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<Reservation> $reservations with their guests and bookers loaded
     *
     * @return array<int, GuestCheckInMissingData> keyed by reservation id; complete stays are left out
     */
    public function find(array $reservations): array
    {
        $config = $this->configService->findConfig();
        $config = true === $config?->isEnabled() ? $config : null;
        $required = null === $config ? [] : self::requiredFields($config);

        $mainGuests = [];
        foreach ($reservations as $reservation) {
            $main = self::mainGuest($reservation);
            if (null !== $main) {
                $mainGuests[(int) $reservation->getId()] = $main;
            }
        }
        if ([] !== array_intersect($required, [GuestCheckInMissingData::ADDRESS, GuestCheckInMissingData::CONTACT])) {
            $this->loadAddresses(array_values($mainGuests));
        }

        $missing = [];
        foreach ($reservations as $reservation) {
            $main = $mainGuests[(int) $reservation->getId()] ?? null;
            $fieldsByGuest = [];
            foreach (self::guests($reservation) as $guest) {
                $fields = self::missingFields($guest, $guest === $main, $required);
                if ([] !== $fields) {
                    $fieldsByGuest[(int) $guest->getId()] = $fields;
                }
            }

            $data = new GuestCheckInMissingData(
                \count($reservation->getCustomers()),
                $reservation->getTotalGuests(),
                GuestCheckInFieldMode::REQUIRED === $config?->getCompanionsMode(),
                $fieldsByGuest,
            );
            if (!$data->isEmpty()) {
                $missing[(int) $reservation->getId()] = $data;
            }
        }

        return $missing;
    }

    /**
     * The fields the settings ask as required, in the order of the form.
     *
     * @return list<string>
     */
    private static function requiredFields(GuestCheckInConfig $config): array
    {
        $modes = [
            GuestCheckInMissingData::BIRTHDAY => $config->getBirthdayMode(),
            GuestCheckInMissingData::NATIONALITY => $config->getNationalityMode(),
            GuestCheckInMissingData::ID_DOCUMENT => $config->getIdDocumentMode(),
            GuestCheckInMissingData::ADDRESS => $config->getAddressMode(),
            GuestCheckInMissingData::CONTACT => $config->getContactMode(),
        ];

        return array_keys(array_filter($modes, static fn (GuestCheckInFieldMode $mode): bool => GuestCheckInFieldMode::REQUIRED === $mode));
    }

    /**
     * The guests of the stay, or the booker while none is recorded: the people the overview
     * lists for it.
     *
     * @return list<Customer>
     */
    private static function guests(Reservation $reservation): array
    {
        $guests = array_values($reservation->getCustomers()->toArray());
        $booker = $reservation->getBooker();

        return [] === $guests && null !== $booker ? [$booker] : $guests;
    }

    private static function mainGuest(Reservation $reservation): ?Customer
    {
        $booker = $reservation->getBooker();
        if (null !== $booker && ($reservation->getCustomers()->isEmpty() || $reservation->getCustomers()->contains($booker))) {
            return $booker;
        }

        return self::guests($reservation)[0] ?? null;
    }

    /**
     * @param list<string> $required
     *
     * @return list<string>
     */
    private static function missingFields(Customer $guest, bool $isMain, array $required): array
    {
        $missing = [];
        foreach ($required as $field) {
            $lacks = match ($field) {
                GuestCheckInMissingData::BIRTHDAY => null === $guest->getBirthday(),
                GuestCheckInMissingData::NATIONALITY => self::isBlank($guest->getNationality()),
                GuestCheckInMissingData::ID_DOCUMENT => $isMain && (null === $guest->getIdType() || self::isBlank($guest->getIDNumber())),
                GuestCheckInMissingData::ADDRESS => $isMain && !self::hasAddress($guest),
                GuestCheckInMissingData::CONTACT => $isMain && !self::hasContact($guest),
                default => false,
            };
            if ($lacks) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /** Street, postcode, city and country in one of the guest's addresses. */
    private static function hasAddress(Customer $guest): bool
    {
        foreach ($guest->getCustomerAddresses() as $address) {
            if (!self::isBlank($address->getAddress()) && !self::isBlank($address->getZip())
                && !self::isBlank($address->getCity()) && !self::isBlank($address->getCountry())) {
                return true;
            }
        }

        return false;
    }

    /** An email address and a phone number, as the form asks for both. */
    private static function hasContact(Customer $guest): bool
    {
        $addresses = $guest->getCustomerAddresses()->toArray();
        $email = array_filter($addresses, static fn (CustomerAddresses $address): bool => !self::isBlank($address->getEmail()));
        $phone = array_filter($addresses, static fn (CustomerAddresses $address): bool => !self::isBlank($address->getPhone()) || !self::isBlank($address->getMobilePhone()));

        return [] !== $email && [] !== $phone;
    }

    private static function isBlank(?string $value): bool
    {
        return null === $value || '' === trim($value);
    }

    /**
     * Loads the addresses of all these guests in one query rather than one per guest; the
     * fetch join fills their address collections that are not loaded yet.
     *
     * @param list<Customer> $guests
     */
    private function loadAddresses(array $guests): void
    {
        $ids = [];
        foreach ($guests as $guest) {
            $addresses = $guest->getCustomerAddresses();
            if ($addresses instanceof PersistentCollection && !$addresses->isInitialized() && null !== $guest->getId()) {
                $ids[] = $guest->getId();
            }
        }
        if ([] === $ids) {
            return;
        }

        $this->em->createQueryBuilder()
            ->select('c', 'a')
            ->from(Customer::class, 'c')
            ->leftJoin('c.customerAddresses', 'a')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique($ids)))
            ->getQuery()
            ->getResult();
    }
}
