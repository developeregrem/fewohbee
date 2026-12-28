<?php

declare(strict_types=1);

namespace App\Service\OnlineBooking;

use App\Entity\Customer;
use App\Entity\CustomerAddresses;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Intl\Countries;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Compares the details given in an online booking with the guest it was matched to.
 *
 * A returning guest is found by the e-mail address alone, and nothing stored about them is
 * overwritten: anybody can type in an address that is not theirs. The host has to learn what was
 * given instead, e.g. a new postal address or a partner booking with the shared e-mail address.
 */
final readonly class KnownGuestDetails
{
    public function __construct(
        private TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')]
        private string $installationLocale,
    ) {
    }

    /**
     * Whether first and last name are those of the guest; a name not stored yet fits any.
     *
     * @param array<string, string> $given booker details of the online booking
     */
    public function isSamePerson(Customer $guest, array $given): bool
    {
        return self::fits($guest->getFirstname(), $given['firstname'] ?? '')
            && self::fits($guest->getLastname(), $given['lastname'] ?? '');
    }

    /**
     * The given details the guest is not stored with, as a note for the host in the language of
     * the installation; null when there are none.
     *
     * @param array<string, string> $given booker details of the online booking
     */
    public function noteOnDifferences(Customer $guest, array $given): ?string
    {
        $given = array_map(static fn (string $value): string => trim((string) preg_replace('/\s+/u', ' ', $value)), $given);
        $given += array_fill_keys(['salutation', 'firstname', 'lastname', 'company', 'address', 'zip', 'city', 'country', 'phone'], '');
        $addresses = array_values($guest->getCustomerAddresses()->toArray());
        $details = [];

        if (!$this->isSamePerson($guest, $given)) {
            $details[] = trim($given['salutation'].' '.$given['firstname'].' '.$given['lastname']);
        }
        if (!array_any($addresses, static fn (CustomerAddresses $address): bool => self::same($address->getCompany(), $given['company']))) {
            $details[] = $given['company'];
        }
        if (!array_any($addresses, static fn (CustomerAddresses $address): bool => self::isAddress($address, $given))) {
            $details[] = $given['address'];
            $details[] = trim($given['zip'].' '.$given['city']);
            if (!array_any($addresses, static fn (CustomerAddresses $address): bool => self::same($address->getCountry(), $given['country']))) {
                $details[] = Countries::exists($given['country']) ? Countries::getName($given['country'], $this->installationLocale) : $given['country'];
            }
        }
        if (!array_any($addresses, static fn (CustomerAddresses $address): bool => self::samePhone($address->getPhone(), $given['phone']) || self::samePhone($address->getMobilePhone(), $given['phone']))) {
            $details[] = $given['phone'];
        }

        $details = array_filter($details, static fn (string $detail): bool => '' !== $detail);
        if ([] === $details) {
            return null;
        }

        return $this->translator->trans('online_booking.remark.different_details', ['%details%' => implode(', ', $details)], null, $this->installationLocale);
    }

    /** @param array<string, string> $given */
    private static function isAddress(CustomerAddresses $address, array $given): bool
    {
        return self::same(self::street($address->getAddress()), self::street($given['address']))
            && self::same($address->getZip(), $given['zip'])
            && self::same($address->getCity(), $given['city'])
            && self::same($address->getCountry(), $given['country']);
    }

    private static function fits(?string $stored, string $given): bool
    {
        return '' === self::plain($stored) || self::same($stored, $given);
    }

    private static function same(?string $stored, ?string $given): bool
    {
        return self::plain($stored) === self::plain($given);
    }

    /** With or without the country code: +49 171 23456 is 0171 23456. */
    private static function samePhone(?string $stored, string $given): bool
    {
        [$stored, $given] = array_map(static fn (?string $phone): string => ltrim((string) preg_replace('/\D/', '', (string) $phone), '0'), [$stored, $given]);
        if ('' === $stored || '' === $given) {
            return $stored === $given;
        }

        return str_ends_with($stored, $given) || str_ends_with($given, $stored);
    }

    /** "Musterstraße 5" and "Musterstr. 5" are one address. */
    private static function street(?string $street): string
    {
        return (string) preg_replace('/stra(?:ß|ss)e/iu', 'str', (string) $street);
    }

    /** Case, spaces, punctuation and the way umlauts are written make no difference. */
    private static function plain(?string $value): string
    {
        $value = strtr(mb_strtolower((string) $value), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);

        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value);
    }
}
