<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Appartment;
use App\Entity\CalendarSyncImport;
use App\Entity\Reservation;
use App\Entity\ReservationOrigin;
use App\Entity\ReservationStatus;
use App\Entity\RoomBlock;
use App\Repository\CalendarSyncImportRepository;
use App\Repository\ReservationRepository;
use App\Service\Calendar\Sync\ReservationCalendarImportService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Verify iCal import syncing and conflict handling. */
final class ReservationCalendarImportServiceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private static int $apartmentCounter = 1;

    /** Boot the kernel and prepare the entity manager. */
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->em = static::getContainer()->get(ManagerRegistry::class)->getManager();
    }

    public function testStoredPrivateFeedRecordsAnErrorWithoutImportingReservations(): void
    {
        $import = $this->createImport('http://192.168.1.1/calendar.ics', CalendarSyncImport::CONFLICT_MARK);
        $service = $this->createServiceWithResponses([
            $import->getUrl() => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n",
        ]);

        $service->syncImport($import);

        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertSame($translator->trans('calendar.sync.import.error.unreachable'), $import->getLastSyncError());
        self::assertNotNull($import->getLastSyncAt());
        self::assertSame([], $this->getReservationRepository()->findBy(['calendarSyncImport' => $import]));
    }

    public function testCalendarTooComplexToReadRecordsAnErrorWithoutImportingReservations(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/huge', CalendarSyncImport::CONFLICT_MARK);
        $service = $this->createServiceWithResponses([
            $import->getUrl() => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
                .str_repeat("X:1\r\n", \App\Service\Calendar\Sync\Ics\IcsOccurrenceReader::MAX_STRUCTURE_ELEMENTS)
                ."END:VCALENDAR\r\n",
        ]);

        $service->syncImport($import);

        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertSame($translator->trans('calendar.sync.import.error.too_complex'), $import->getLastSyncError());
        self::assertSame([], $this->getReservationRepository()->findBy(['calendarSyncImport' => $import]));
    }

    /** Ensure a valid iCal feed creates a reservation with import metadata. */
    public function testImportCreatesReservation(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/create', CalendarSyncImport::CONFLICT_MARK);
        $uid = 'uid-create-1';
        $start = new \DateTimeImmutable('+2 days');
        $end = new \DateTimeImmutable('+4 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end, 'Test description'),
        ]);

        $service->syncImport($import);

        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        self::assertFalse($reservation->isConflict());
        self::assertSame('Test description', $reservation->getRemark());
        self::assertSame($import->getReservationOrigin()->getId(), $reservation->getReservationOrigin()->getId());
        self::assertSame($import->getReservationStatus()->getId(), $reservation->getReservationStatus()->getId());
        self::assertSame($start->format('Y-m-d'), $reservation->getStartDate()->format('Y-m-d'));
        self::assertSame($end->format('Y-m-d'), $reservation->getEndDate()->format('Y-m-d'));
        self::assertSame(2, $reservation->getPersons());
        $defaultAdult = static::getContainer()->get(\App\Repository\GuestCategoryRepository::class)->findDefaultAdult();
        self::assertNotNull($defaultAdult);
        self::assertSame([$defaultAdult->getId() => 2], $reservation->getGuestCounts());
    }

    /** Ensure an empty but valid calendar is recorded as a successful synchronization. */
    public function testEmptyCalendarCompletesSuccessfully(): void
    {
        $import = $this->createImport(
            'https://93.184.216.34/ical/empty',
            CalendarSyncImport::CONFLICT_MARK,
        );
        $service = $this->createServiceWithResponses([
            $import->getUrl() => <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//New property//Calendar//EN
END:VCALENDAR
ICS,
        ]);

        $service->syncImport($import);

        self::assertNotNull($import->getLastSyncAt());
        self::assertNull($import->getLastSyncError());
    }

    /** Ensure a user-confirmed portal block label does not create a reservation. */
    public function testImportSkipsUserExcludedSummaryVariation(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/excluded', CalendarSyncImport::CONFLICT_MARK);
        $import->setExcludedSummaryTerms(['Not available']);
        $this->em->flush();
        $uid = 'uid-excluded-1';
        $start = new \DateTimeImmutable('+2 days');
        $end = new \DateTimeImmutable('+4 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal(
                $uid,
                $start,
                $end,
                summary: 'Airbnb (Not available)',
            ),
        ]);

        $service->syncImport($import);

        self::assertNull($this->getReservationRepository()->findOneByRefUidAndImport($uid, $import));
    }

    /** Verify that an existing reservation keeps manually edited fields when the UID matches. */
    public function testImportUpdatesReservationWhenUidMatches(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/update', CalendarSyncImport::CONFLICT_MARK);
        $uid = 'uid-update-1';
        $oldStart = new \DateTime('+1 day');
        $oldEnd = new \DateTime('+2 days');
        $reservation = $this->createReservation($import, $uid, $oldStart, $oldEnd);
        $manualOrigin = $this->createReservationOrigin('Manual Origin Update');
        $manualStatus = $this->createReservationStatus('Manual Status Update');
        $reservation->setReservationOrigin($manualOrigin);
        $reservation->setReservationStatus($manualStatus);
        $reservation->setRemark('Manual note');
        $this->em->flush();
        $newStart = new \DateTimeImmutable('+3 days');
        $newEnd = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $newStart, $newEnd, 'Updated description'),
        ]);

        $service->syncImport($import);

        $this->em->refresh($reservation);
        self::assertSame($newStart->format('Y-m-d'), $reservation->getStartDate()->format('Y-m-d'));
        self::assertSame($newEnd->format('Y-m-d'), $reservation->getEndDate()->format('Y-m-d'));
        self::assertSame('Manual note', $reservation->getRemark());
        self::assertSame($manualOrigin->getId(), $reservation->getReservationOrigin()->getId());
        self::assertSame($manualStatus->getId(), $reservation->getReservationStatus()->getId());
        self::assertFalse($reservation->isConflict());
    }

    /** Verify room moves against persisted bookings and blocks for every conflict strategy. */
    #[DataProvider('movedReservationConflictCases')]
    public function testMovedReservationUsesCurrentRoomForConflicts(
        string $strategy,
        bool $blockCurrentRoom,
        bool $useRoomBlock,
    ): void {
        $import = $this->createImport('https://93.184.216.34/ical/moved', $strategy);
        $uid = 'uid-moved';
        $start = new \DateTimeImmutable('today +3 days');
        $end = new \DateTimeImmutable('today +5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end),
        ]);
        $service->syncImport($import);
        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        $reservationId = $reservation->getId();

        $currentRoom = $this->createApartment();
        $reservation->setAppartment($currentRoom);
        $localStart = new \DateTime('today +6 days');
        $localEnd = new \DateTime('today +8 days');
        $reservation->setStartDate($localStart);
        $reservation->setEndDate($localEnd);
        $this->em->flush();

        $occupiedRoom = $blockCurrentRoom ? $currentRoom : $import->getApartment();
        if ($useRoomBlock) {
            $obstacle = (new RoomBlock())
                ->setAppartment($occupiedRoom)
                ->setStartDate($start)
                ->setEndDate($end)
                ->setReason('Maintenance');
            $this->em->persist($obstacle);
        } else {
            $obstacle = $this->createReservation(
                $import,
                'manual-reservation',
                \DateTime::createFromImmutable($start),
                \DateTime::createFromImmutable($end),
            );
            $obstacle->setAppartment($occupiedRoom);
            $obstacle->setCalendarSyncImport(null);
            $obstacle->setRefUid(null);
        }
        $this->em->flush();

        $service->syncImport($import);

        $this->em->refresh($reservation);
        self::assertSame($reservationId, $reservation->getId());
        self::assertSame($currentRoom->getId(), $reservation->getAppartment()->getId());
        self::assertSame($import->getId(), $reservation->getCalendarSyncImport()?->getId());
        $skipped = $blockCurrentRoom && CalendarSyncImport::CONFLICT_SKIP === $strategy;
        self::assertSame(($skipped ? $localStart : $start)->format('Y-m-d'), $reservation->getStartDate()->format('Y-m-d'));
        self::assertSame(($skipped ? $localEnd : $end)->format('Y-m-d'), $reservation->getEndDate()->format('Y-m-d'));
        self::assertSame(
            $blockCurrentRoom && !$skipped && ($useRoomBlock || CalendarSyncImport::CONFLICT_MARK === $strategy),
            $reservation->isConflict(),
        );
        self::assertFalse($reservation->isConflictIgnored());
        $this->em->refresh($obstacle);
        self::assertSame($occupiedRoom->getId(), $obstacle->getAppartment()->getId());
        if ($obstacle instanceof Reservation) {
            self::assertSame(
                $blockCurrentRoom && CalendarSyncImport::CONFLICT_OVERWRITE === $strategy,
                $obstacle->isConflict(),
            );
        }
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function movedReservationConflictCases(): iterable
    {
        foreach ([CalendarSyncImport::CONFLICT_MARK, CalendarSyncImport::CONFLICT_SKIP, CalendarSyncImport::CONFLICT_OVERWRITE] as $strategy) {
            foreach (['original room' => false, 'current room' => true] as $room => $blockCurrentRoom) {
                foreach (['reservation' => false, 'room block' => true] as $obstacle => $useRoomBlock) {
                    yield $strategy.' / '.$room.' / '.$obstacle => [$strategy, $blockCurrentRoom, $useRoomBlock];
                }
            }
        }
    }

    /** Verify that conflict updates also preserve manually edited fields. */
    public function testImportMarksExistingReservationAsConflictWithoutOverwritingManualFields(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/update-conflict', CalendarSyncImport::CONFLICT_MARK);
        $uid = 'uid-update-conflict-1';
        $reservation = $this->createReservation($import, $uid, new \DateTime('+1 day'), new \DateTime('+2 days'));
        $manualOrigin = $this->createReservationOrigin('Manual Origin Conflict');
        $manualStatus = $this->createReservationStatus('Manual Status Conflict');
        $reservation->setReservationOrigin($manualOrigin);
        $reservation->setReservationStatus($manualStatus);
        $reservation->setRemark('Manual conflict note');
        $this->em->flush();

        $this->createReservation($import, 'uid-blocking-conflict-1', new \DateTime('+3 days'), new \DateTime('+6 days'));
        $newStart = new \DateTimeImmutable('+4 days');
        $newEnd = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $newStart, $newEnd, 'Updated conflict description'),
        ]);

        $service->syncImport($import);

        $this->em->refresh($reservation);
        self::assertSame($newStart->format('Y-m-d'), $reservation->getStartDate()->format('Y-m-d'));
        self::assertSame($newEnd->format('Y-m-d'), $reservation->getEndDate()->format('Y-m-d'));
        self::assertSame('Manual conflict note', $reservation->getRemark());
        self::assertSame($manualOrigin->getId(), $reservation->getReservationOrigin()->getId());
        self::assertSame($manualStatus->getId(), $reservation->getReservationStatus()->getId());
        self::assertTrue($reservation->isConflict());
        self::assertFalse($reservation->isConflictIgnored());
    }

    /** Verify that the mark strategy creates a conflict reservation for overlaps. */
    public function testConflictStrategyMarkCreatesConflictReservation(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/mark', CalendarSyncImport::CONFLICT_MARK);
        $this->createReservation($import, 'uid-existing-1', new \DateTime('+2 days'), new \DateTime('+4 days'));
        $uid = 'uid-mark-1';
        $start = new \DateTimeImmutable('+3 days');
        $end = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end),
        ]);

        $service->syncImport($import);

        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        self::assertTrue($reservation->isConflict());
        self::assertFalse($reservation->isConflictIgnored());
    }

    /** Verify that the skip strategy ignores conflicting events. */
    public function testConflictStrategySkipIgnoresConflictingReservation(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/skip', CalendarSyncImport::CONFLICT_SKIP);
        $this->createReservation($import, 'uid-existing-2', new \DateTime('+2 days'), new \DateTime('+4 days'));
        $uid = 'uid-skip-1';
        $start = new \DateTimeImmutable('+3 days');
        $end = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end),
        ]);

        $service->syncImport($import);

        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNull($reservation);
    }

    /** Verify that the overwrite strategy marks conflicts and stores the new reservation. */
    public function testConflictStrategyOverwriteMarksExistingAndCreatesNew(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/overwrite', CalendarSyncImport::CONFLICT_OVERWRITE);
        $existing = $this->createReservation($import, 'uid-existing-3', new \DateTime('+2 days'), new \DateTime('+4 days'));
        $uid = 'uid-overwrite-1';
        $start = new \DateTimeImmutable('+3 days');
        $end = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end),
        ]);

        $service->syncImport($import);

        $this->em->refresh($existing);
        self::assertTrue($existing->isConflict());
        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        self::assertFalse($reservation->isConflict());
    }

    /** Ensure canceled reservations do not trigger conflicts during import. */
    public function testCanceledReservationDoesNotTriggerConflict(): void
    {
        $import = $this->createImport('https://93.184.216.34/ical/canceled', CalendarSyncImport::CONFLICT_MARK);
        $canceledStatus = $this->getCanceledStatus();
        $this->createReservationWithStatus(
            $import,
            'uid-canceled-1',
            new \DateTime('+2 days'),
            new \DateTime('+4 days'),
            $canceledStatus
        );
        $uid = 'uid-canceled-2';
        $start = new \DateTimeImmutable('+3 days');
        $end = new \DateTimeImmutable('+5 days');
        $service = $this->createServiceWithResponses([
            $import->getUrl() => $this->buildIcal($uid, $start, $end),
        ]);

        $service->syncImport($import);

        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        self::assertFalse($reservation->isConflict());
    }

    /** @return iterable<string, array{bool}> */
    public static function dstSwitches(): iterable
    {
        yield 'autumn' => [false];
        yield 'spring' => [true];
    }

    /**
     * Ensure a stay spanning a daylight saving switch keeps its departure day
     * and does not collide with a reservation arriving on that day.
     */
    #[DataProvider('dstSwitches')]
    public function testStayAcrossDstSwitchKeepsDepartureAndTouchesFollowingStay(bool $intoDst): void
    {
        $switchDay = $this->nextDstSwitchDay($intoDst);
        $start = $switchDay->modify('-10 days');
        $end = $switchDay->modify('+5 days');
        $import = $this->createImport('https://93.184.216.34/ical/dst-'.($intoDst ? 'spring' : 'autumn'), CalendarSyncImport::CONFLICT_MARK);
        $this->createReservation($import, 'uid-dst-following', \DateTime::createFromImmutable($end), \DateTime::createFromImmutable($end->modify('+3 days')));
        $uid = 'uid-dst-stay';
        $service = $this->createServiceWithResponses([
            $import->getUrl() => implode("\r\n", [
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'BEGIN:VEVENT',
                'UID:'.$uid,
                'DTSTAMP:20260101T000000Z',
                'DTSTART;VALUE=DATE:'.$start->format('Ymd'),
                'DTEND;VALUE=DATE:'.$end->format('Ymd'),
                'SUMMARY:CLOSED - Not available',
                'END:VEVENT',
                'END:VCALENDAR',
            ]),
        ]);

        $service->syncImport($import);

        $reservation = $this->getReservationRepository()->findOneByRefUidAndImport($uid, $import);
        self::assertNotNull($reservation);
        self::assertSame($start->format('Y-m-d'), $reservation->getStartDate()->format('Y-m-d'));
        self::assertSame($end->format('Y-m-d'), $reservation->getEndDate()->format('Y-m-d'));
        self::assertFalse($reservation->isConflict());
    }

    /**
     * Midnight of the next day on which the default zone enters ($intoDst) or
     * leaves daylight saving time.
     */
    private function nextDstSwitchDay(bool $intoDst): \DateTimeImmutable
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $now = time();
        foreach ($zone->getTransitions($now, $now + 2 * 366 * 86400) as $index => $transition) {
            if (0 < $index && $transition['isdst'] === $intoDst) {
                return (new \DateTimeImmutable('@'.$transition['ts']))->setTimezone($zone)->setTime(0, 0);
            }
        }

        self::markTestSkipped('The default time zone has no daylight saving switch.');
    }

    /**
     * Build a ReservationCalendarImportService with mocked HTTP responses keyed by URL.
     * Public IP literals avoid DNS lookups; the mock never sends real requests.
     *
     * @param array<string, string> $responses
     */
    private function createServiceWithResponses(array $responses): ReservationCalendarImportService
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use ($responses) {
            return new MockResponse($responses[$url] ?? '', ['http_code' => 200]);
        });
        $cache = static::getContainer()->get(CacheInterface::class);
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $synchronizer = new \App\Service\Calendar\Sync\ImportedReservationSynchronizer(
            $this->em,
            $eventDispatcher,
            $this->getReservationRepository(),
            static::getContainer()->get(\App\Service\AvailabilityService::class),
            static::getContainer()->get(\App\Repository\GuestCategoryRepository::class),
            static::getContainer()->get(\App\Service\ReservationService::class),
            static::getContainer()->get(\App\Service\Pricing\PricePromiseService::class),
        );

        return new ReservationCalendarImportService(
            $this->em,
            static::getContainer()->get(CalendarSyncImportRepository::class),
            new \App\Service\Calendar\Sync\Ics\IcsFeedClient($httpClient),
            $cache,
            $translator,
            new \App\Service\Calendar\Sync\Ics\IcsOccurrenceReader(),
            $synchronizer,
            new \App\Service\Calendar\Sync\CalendarImportSummaryMatcher(),
        );
    }

    /** Persist a calendar import with required relations. */
    private function createImport(string $url, string $strategy): CalendarSyncImport
    {
        $import = new CalendarSyncImport();
        $import->setName('Test Import');
        $import->setUrl($url);
        $import->setIsActive(true);
        $import->setConflictStrategy($strategy);
        $import->setApartment($this->createApartment());
        $import->setReservationOrigin($this->getAnyOrigin());
        $import->setReservationStatus($this->getAnyStatus());
        $this->em->persist($import);
        $this->em->flush();

        return $import;
    }

    /** Persist a dedicated reservation origin for preservation checks. */
    private function createReservationOrigin(string $name): ReservationOrigin
    {
        $origin = new ReservationOrigin();
        $origin->setName($name);
        $this->em->persist($origin);
        $this->em->flush();

        return $origin;
    }

    /** Persist a dedicated blocking reservation status for preservation checks. */
    private function createReservationStatus(string $name): ReservationStatus
    {
        $status = new ReservationStatus();
        $status->setName($name);
        $status->setColor('#123456');
        $status->setContrastColor('#ffffff');
        $status->setIsBlocking(true);
        $this->em->persist($status);
        $this->em->flush();

        return $status;
    }

    /** Persist a reservation that can be used as a conflict baseline. */
    private function createReservation(
        CalendarSyncImport $import,
        string $uid,
        \DateTime $start,
        \DateTime $end
    ): Reservation {
        return $this->createReservationWithStatus($import, $uid, $start, $end, $import->getReservationStatus());
    }

    /** Persist a reservation with a specific status. */
    private function createReservationWithStatus(
        CalendarSyncImport $import,
        string $uid,
        \DateTime $start,
        \DateTime $end,
        ReservationStatus $status
    ): Reservation {
        $reservation = new Reservation();
        $reservation->setAppartment($import->getApartment());
        $reservation->setStartDate($start);
        $reservation->setEndDate($end);
        $reservation->setPersons(1);
        $reservation->setReservationOrigin($import->getReservationOrigin());
        $reservation->setReservationStatus($status);
        $reservation->setRefUid($uid);
        $reservation->setCalendarSyncImport($import);
        $reservation->setIsConflict(false);
        $reservation->setIsConflictIgnored(false);
        $reservation->setUuid(\Symfony\Component\Uid\Uuid::v4());
        $this->em->persist($reservation);
        $this->em->flush();

        return $reservation;
    }

    /** Build a minimal iCal payload for a single event. */
    private function buildIcal(
        string $uid,
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        ?string $description = null,
        ?string $summary = null,
    ): string {
        $lines = [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'UID:'.$uid,
            'DTSTAMP:'.$start->format('Ymd'),
            'DTSTART:'.$start->format('Ymd'),
            'DTEND:'.$end->format('Ymd'),
        ];
        if (null !== $summary) {
            $lines[] = 'SUMMARY:'.$summary;
        }
        if (null !== $description) {
            $lines[] = 'DESCRIPTION:'.$description;
        }
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        return implode("\n", $lines);
    }

    /** Create a dedicated apartment to isolate reservation conflicts. */
    private function createApartment(): Appartment
    {
        $apartment = new Appartment();
        $apartment->setNumber($this->buildApartmentNumber());
        $apartment->setBedsMax(2);
        $apartment->setDescription('Test Apartment');
        $apartment->setObject($this->getAnySubsidiary());
        $this->em->persist($apartment);
        $this->em->flush();

        return $apartment;
    }

    /** Build a unique apartment number for tests. */
    private function buildApartmentNumber(): string
    {
        $number = 'T'.str_pad((string) self::$apartmentCounter, 3, '0', STR_PAD_LEFT);
        self::$apartmentCounter++;

        return $number;
    }

    /** Fetch any existing subsidiary from fixtures. */
    private function getAnySubsidiary(): \App\Entity\Subsidiary
    {
        $subsidiary = $this->em->getRepository(\App\Entity\Subsidiary::class)->findOneBy([]);
        self::assertNotNull($subsidiary, 'A subsidiary must exist in fixtures.');

        return $subsidiary;
    }

    /** Fetch any existing reservation origin from fixtures. */
    private function getAnyOrigin(): ReservationOrigin
    {
        $origin = $this->em->getRepository(ReservationOrigin::class)->findOneBy([]);
        self::assertNotNull($origin, 'A reservation origin must exist in fixtures.');

        return $origin;
    }

    /** Fetch the canceled/no-show status from fixtures. */
    private function getCanceledStatus(): ReservationStatus
    {
        $status = $this->em->getRepository(ReservationStatus::class)->findOneBy([
            'code' => ReservationStatus::CODE_CANCELED_NOSHOW,
        ]);
        self::assertNotNull($status, 'Canceled/no-show status must exist in fixtures.');

        return $status;
    }

    /** Fetch any existing reservation status from fixtures. */
    private function getAnyStatus(): ReservationStatus
    {
        $status = $this->em->getRepository(ReservationStatus::class)->findOneBy(['isBlocking' => true]);
        if (!$status instanceof ReservationStatus) {
            $status = $this->em->getRepository(ReservationStatus::class)->findOneBy([]);
        }
        self::assertNotNull($status, 'A reservation status must exist in fixtures.');

        return $status;
    }

    /** Resolve the reservation repository for assertions. */
    private function getReservationRepository(): ReservationRepository
    {
        /** @var \App\Repository\ReservationRepository $repository */
        $repository = $this->em->getRepository(Reservation::class);

        return $repository;
    }
}
