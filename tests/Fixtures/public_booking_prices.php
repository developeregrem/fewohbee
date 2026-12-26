<?php

declare(strict_types=1);

use App\Entity\Appartment;
use App\Entity\Customer;
use App\Entity\Enum\PublicBookingMode;
use App\Entity\Enum\PublicBookingTheme;
use App\Entity\OnlineBookingConfig;
use App\Entity\Price;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Kernel;

/*
 * Online booking for the browser tests: single and double rooms with compulsory and optional
 * extras. Without arguments it sets everything up and prints a snapshot; with the snapshot it
 * puts everything back, including the bookings made since. With the snapshot and `bookings` it
 * prints those bookings instead.
 */
if ('test' !== getenv('APP_ENV')) {
    throw new RuntimeException('This fixture requires the test environment.');
}

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();
$connection = $em->getConnection();

if (isset($argv[1])) {
    $snapshot = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
    $newerThan = static fn (string $class, int $id): array => $em->getRepository($class)->createQueryBuilder('e')
        ->where('e.id > :id')->setParameter('id', $id)->orderBy('e.id')->getQuery()->getResult();
    $bookings = $newerThan(Reservation::class, $snapshot['lastReservationId']);

    if ('bookings' === ($argv[2] ?? null)) {
        echo json_encode(array_map(static fn (Reservation $booking): array => [
            'roomId' => $booking->getAppartment()?->getId(),
            'from' => $booking->getStartDate()->format('Y-m-d'),
            'to' => $booking->getEndDate()->format('Y-m-d'),
            'persons' => $booking->getPersons(),
            'booker' => $booking->getBooker()?->getFirstname().' '.$booking->getBooker()?->getLastname(),
            'remark' => $booking->getRemark(),
            'extras' => $booking->getPrices()->map(static fn (Price $price): string => $price->getDescription())->getValues(),
        ], $bookings), JSON_THROW_ON_ERROR);

        return;
    }

    foreach ($bookings as $booking) {
        $em->remove($booking);
    }
    $em->flush();
    foreach ($newerThan(Customer::class, $snapshot['lastCustomerId']) as $customer) {
        foreach ($customer->getCustomerAddresses() as $address) {
            $em->remove($address);
        }
        $em->remove($customer);
    }
    foreach ($snapshot['priceIds'] as $id) {
        $price = $em->find(Price::class, $id);
        if ($price instanceof Price) {
            $em->remove($price);
        }
    }
    $em->flush();
    if (false === $snapshot['config']) {
        $connection->delete('online_booking_config', ['id' => $snapshot['configId']]);
    } else {
        $connection->update('online_booking_config', $snapshot['config'], ['id' => $snapshot['configId']]);
    }

    return;
}

$previousConfig = $connection->fetchAssociative('SELECT * FROM online_booking_config ORDER BY id LIMIT 1');
$config = false === $previousConfig ? new OnlineBookingConfig() : $em->find(OnlineBookingConfig::class, $previousConfig['id']);
$origin = $em->getRepository(ReservationOrigin::class)->findOneBy([], ['id' => 'ASC']);
// The first one of the sample data is "cancelled", which would leave a booked room free.
$status = $em->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true], ['id' => 'ASC']);
$rooms = [];
$roomIds = [];
foreach ($em->getRepository(Appartment::class)->findBy(['active' => true], ['id' => 'ASC']) as $room) {
    $rooms[$room->getBedsMax()] ??= $room;
    $roomIds[$room->getBedsMax()][] = (int) $room->getId();
}
if (!$config instanceof OnlineBookingConfig || null === $origin || null === $status || !isset($rooms[1], $rooms[2])) {
    throw new RuntimeException('The public booking fixture needs the standard sample data.');
}

$config->setEnabled(true)
    ->setTheme(PublicBookingTheme::MODERN)
    ->setMode(PublicBookingMode::SEARCH)
    ->setBookingMode(OnlineBookingConfig::BOOKING_MODE_INQUIRY)
    ->setSubsidiariesMode(OnlineBookingConfig::SUBSIDIARIES_MODE_ALL)
    ->setRoomsMode(OnlineBookingConfig::ROOMS_MODE_SELECTED)
    ->setSelectedRoomIds([(int) $rooms[1]->getId(), (int) $rooms[2]->getId()])
    ->setReservationOriginId($origin->getId())
    ->setInquiryReservationStatusId($status->getId())
    ->setBookingReservationStatusId($status->getId())
    ->setBookingHorizonMonths(null);
$em->persist($config);

$prices = [];
foreach ([
    ['Frühstück', 8, false, false, $rooms[2]->getRoomCategory(), true],
    ['Wäschepaket', 12, true, false, $rooms[2]->getRoomCategory(), true],
    ['Heizung', 3, false, true, $rooms[1]->getRoomCategory(), true],
    ['Endreinigung', 40, true, false, null, true],
    ['Servicepauschale', 2, false, true, null, true],
    ['Parkplatz', 5, true, false, null, false],
] as [$label, $amount, $flat, $perRoom, $category, $mandatory]) {
    $price = new Price();
    $price->setDescription($label);
    $price->setPrice($amount);
    $price->setType(1);
    $price->setActive(true);
    $price->setVat(19);
    $price->setAllDays(true);
    $price->setIsBookableOnline(true)->setIsMandatoryOnline($mandatory)->setIsFlatPrice($flat)->setIsPerRoom($perRoom);
    $price->addReservationOrigin($origin);
    if (null !== $category) {
        $price->addRoomCategory($category);
    }
    $em->persist($price);
    $prices[] = $price;
}
$em->flush();

$lastId = static fn (string $class): int => (int) $em->getRepository($class)->createQueryBuilder('e')
    ->select('MAX(e.id)')->getQuery()->getSingleScalarResult();

echo json_encode([
    // By number of beds; rooms with the same number share category and price.
    'roomIds' => $roomIds,
    'lastReservationId' => $lastId(Reservation::class),
    'lastCustomerId' => $lastId(Customer::class),
    'config' => $previousConfig,
    'configId' => $config->getId(),
    'priceIds' => array_map(static fn (Price $price): int => (int) $price->getId(), $prices),
], JSON_THROW_ON_ERROR);
