<?php

declare(strict_types=1);

use App\Entity\Appartment;
use App\Entity\Enum\PublicBookingMode;
use App\Entity\Enum\PublicBookingTheme;
use App\Entity\OnlineBookingConfig;
use App\Entity\Price;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Kernel;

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
$status = $em->getRepository(ReservationStatus::class)->findOneBy([], ['id' => 'ASC']);
$rooms = [];
foreach ($em->getRepository(Appartment::class)->findBy(['active' => true], ['id' => 'ASC']) as $room) {
    $rooms[$room->getBedsMax()] ??= $room;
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

echo json_encode([
    'config' => $previousConfig,
    'configId' => $config->getId(),
    'priceIds' => array_map(static fn (Price $price): int => (int) $price->getId(), $prices),
], JSON_THROW_ON_ERROR);
