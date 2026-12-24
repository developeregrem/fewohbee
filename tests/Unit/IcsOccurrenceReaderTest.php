<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dto\Ics\IcsOccurrence;
use App\Exception\IcsFeedException;
use App\Exception\IcsFeedFailure;
use App\Service\Calendar\Sync\Ics\IcsOccurrenceReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verify the distinct recurrence contracts for portal and custom calendars. */
final class IcsOccurrenceReaderTest extends TestCase
{
    public function testRawEventModeIgnoresRecurrenceRulesAndDates(): void
    {
        $content = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:portal-booking
DTSTART;VALUE=DATE:20300101
DTEND;VALUE=DATE:20300102
DESCRIPTION:Portal reservation
RRULE:FREQ=DAILY;COUNT=3
RDATE;VALUE=DATE:20300110
END:VEVENT
END:VCALENDAR
ICS;

        $result = (new IcsOccurrenceReader())->readEvents(
            $content,
            new \DateTimeZone('Europe/Berlin'),
        );

        self::assertSame(1, $result->sourceEventCount);
        self::assertSame(0, $result->skipped);
        self::assertCount(1, $result->occurrences);
        self::assertSame('portal-booking', $result->occurrences[0]->uid);
        self::assertSame('Portal reservation', $result->occurrences[0]->description);
        self::assertSame('2030-01-01', $result->occurrences[0]->start->format('Y-m-d'));
        self::assertSame('2030-01-02', $result->occurrences[0]->end?->format('Y-m-d'));
    }

    public function testExpandedModeStillMaterializesCustomCalendarRecurrences(): void
    {
        $content = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:custom-series
SUMMARY:Recurring task
DTSTART;VALUE=DATE:20300101
DTEND;VALUE=DATE:20300102
RRULE:FREQ=DAILY;COUNT=3
END:VEVENT
END:VCALENDAR
ICS;

        $result = (new IcsOccurrenceReader())->read(
            $content,
            new \DateTimeZone('Europe/Berlin'),
            new \DateTimeImmutable('2030-01-01', new \DateTimeZone('Europe/Berlin')),
            new \DateTimeImmutable('2030-02-01', new \DateTimeZone('Europe/Berlin')),
        );

        self::assertCount(3, $result->occurrences);
    }

    /**
     * Sabre derives the end as start plus a duration in seconds, which is one
     * hour off once an all-day span crosses a daylight saving switch.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function allDaySpansAcrossDst(): iterable
    {
        yield 'autumn, DTEND' => ['20261004', 'DTEND;VALUE=DATE:20261101', '2026-10-04T00:00:00+02:00', '2026-11-01T00:00:00+01:00'];
        yield 'spring, DTEND' => ['20270320', 'DTEND;VALUE=DATE:20270401', '2027-03-20T00:00:00+01:00', '2027-04-01T00:00:00+02:00'];
        yield 'autumn, DURATION' => ['20261024', 'DURATION:P3D', '2026-10-24T00:00:00+02:00', '2026-10-27T00:00:00+01:00'];
        yield 'spring, DURATION' => ['20270327', 'DURATION:P3D', '2027-03-27T00:00:00+01:00', '2027-03-30T00:00:00+02:00'];
    }

    #[DataProvider('allDaySpansAcrossDst')]
    public function testRawEventModeEndsAllDaySpansAtMidnightAcrossDst(
        string $start,
        string $endLine,
        string $expectedStart,
        string $expectedEnd,
    ): void {
        $content = <<<ICS
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:portal-booking
DTSTART;VALUE=DATE:{$start}
{$endLine}
END:VEVENT
END:VCALENDAR
ICS;

        $result = (new IcsOccurrenceReader())->readEvents(
            $content,
            new \DateTimeZone('Europe/Berlin'),
        );

        self::assertCount(1, $result->occurrences);
        self::assertTrue($result->occurrences[0]->allDay);
        self::assertSame($expectedStart, $result->occurrences[0]->start->format('c'));
        self::assertSame($expectedEnd, $result->occurrences[0]->end?->format('c'));
    }

    public function testExpandedModeEndsAllDayRecurrencesAtMidnightAcrossDst(): void
    {
        $content = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:weekend-series
DTSTART;VALUE=DATE:20270320
DTEND;VALUE=DATE:20270322
RRULE:FREQ=WEEKLY;COUNT=3
END:VEVENT
END:VCALENDAR
ICS;

        $berlin = new \DateTimeZone('Europe/Berlin');
        $result = (new IcsOccurrenceReader())->read(
            $content,
            $berlin,
            new \DateTimeImmutable('2027-03-01', $berlin),
            new \DateTimeImmutable('2027-05-01', $berlin),
        );

        self::assertSame(
            [
                '2027-03-20T00:00:00+01:00 2027-03-22T00:00:00+01:00',
                '2027-03-27T00:00:00+01:00 2027-03-29T00:00:00+02:00',
                '2027-04-03T00:00:00+02:00 2027-04-05T00:00:00+02:00',
            ],
            array_map(
                static fn (IcsOccurrence $o): string => $o->start->format('c').' '.$o->end?->format('c'),
                $result->occurrences,
            ),
        );
    }

    public function testTimedSpanAcrossDstKeepsItsElapsedDuration(): void
    {
        // A timed event is a fixed amount of elapsed time: twelve hours from
        // 21:00 on the night of the spring switch end at 10:00, not 09:00.
        $content = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:night-shift
DTSTART:20270327T200000Z
DTEND:20270328T080000Z
END:VEVENT
END:VCALENDAR
ICS;

        $result = (new IcsOccurrenceReader())->readEvents(
            $content,
            new \DateTimeZone('Europe/Berlin'),
        );

        self::assertFalse($result->occurrences[0]->allDay);
        self::assertSame('2027-03-27T21:00:00+01:00', $result->occurrences[0]->start->format('c'));
        self::assertSame('2027-03-28T10:00:00+02:00', $result->occurrences[0]->end?->format('c'));
    }

    /**
     * Inside Sabre 5.0 each rule loops forever, walks to the year 9999 or never
     * advances (sabre-io/vobject#839).
     *
     * @return iterable<string, array{string}>
     */
    public static function rulesSabreCannotEvaluate(): iterable
    {
        yield 'hour outside the day' => ['RRULE:FREQ=WEEKLY;BYDAY=MO;BYHOUR=24'];
        yield 'year day with a weekday' => ['RRULE:FREQ=YEARLY;BYYEARDAY=1;BYDAY=SU'];
        yield 'minutely with its start excluded' => ["RRULE:FREQ=MINUTELY\r\nEXDATE:20300107T100000Z"];
        yield 'secondly' => ['RRULE:FREQ=SECONDLY'];
        yield 'many month days that never match' => ['RRULE:FREQ=MONTHLY;BYMONTHDAY='.implode(',', range(32, 132))];
    }

    #[DataProvider('rulesSabreCannotEvaluate')]
    public function testRawEventModeNeverEvaluatesTheRule(string $rule): void
    {
        $result = self::withinSeconds(static fn () => (new IcsOccurrenceReader())->readEvents(
            self::singleEvent($rule),
            new \DateTimeZone('UTC'),
        ));

        self::assertSame(0, $result->skipped);
        self::assertCount(1, $result->occurrences);
        self::assertSame('2030-01-07T10:00:00+00:00', $result->occurrences[0]->start->format('c'));
    }

    #[DataProvider('rulesSabreCannotEvaluate')]
    public function testExpandedModeSkipsAnEventWhoseRuleSabreCannotEvaluate(string $rule): void
    {
        $result = self::withinSeconds(static fn () => self::readYear2030(self::singleEvent($rule)));

        self::assertSame(1, $result->skipped);
        self::assertSame([], $result->occurrences);
    }

    /**
     * Valid iCalendar that Sabre never matches as written.
     *
     * @return iterable<string, array{string, list<string>}>
     */
    public static function rulesNormalizedBeforeSabre(): iterable
    {
        yield 'zero-padded hour' => ['RRULE:FREQ=DAILY;COUNT=3;BYHOUR=010', ['2030-01-07', '2030-01-08', '2030-01-09']];
        yield 'zero-padded month' => ['RRULE:FREQ=YEARLY;COUNT=2;BYMONTH=01', ['2030-01-07', '2031-01-07']];
        yield 'repeated weekday' => [
            'RRULE:FREQ=MONTHLY;COUNT=3;BYDAY='.implode(',', array_fill(0, 5000, 'MO')),
            ['2030-01-07', '2030-01-14', '2030-01-21'],
        ];
    }

    /** @param list<string> $expectedDays */
    #[DataProvider('rulesNormalizedBeforeSabre')]
    public function testExpandedModeNormalizesRulesSabreWouldNeverMatch(string $rule, array $expectedDays): void
    {
        $utc = new \DateTimeZone('UTC');
        $result = self::withinSeconds(static fn () => (new IcsOccurrenceReader())->read(
            self::singleEvent($rule),
            $utc,
            new \DateTimeImmutable('2030-01-01', $utc),
            new \DateTimeImmutable('2032-01-01', $utc),
        ));

        self::assertSame(0, $result->skipped);
        self::assertSame($expectedDays, array_map(
            static fn (IcsOccurrence $o): string => $o->start->format('Y-m-d'),
            $result->occurrences,
        ));
    }

    public function testExpandedModeRejectsAFeedBeyondItsOccurrenceBudget(): void
    {
        // Each daily series stays below the per-event cap; together they do not.
        $series = intdiv(IcsOccurrenceReader::MAX_OCCURRENCES_PER_FEED, 365) + 1;
        $events = '';
        for ($i = 0; $i < $series; ++$i) {
            $events .= "BEGIN:VEVENT\r\nUID:daily-$i\r\nSUMMARY:Daily\r\nDTSTART;VALUE=DATE:20300101\r\nRRULE:FREQ=DAILY\r\nEND:VEVENT\r\n";
        }

        $this->expectTooComplex(static fn () => self::readYear2030("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n{$events}END:VCALENDAR\r\n"));
    }

    public function testExpandedModeRejectsAFeedBeyondItsTimeBudget(): void
    {
        // A Tuesday rule stepping in weeks from a Monday never matches, so
        // Sabre walks it to the year 9999 - a fraction of a second per series.
        $events = '';
        for ($i = 0; $i < 2; ++$i) {
            $events .= "BEGIN:VEVENT\r\nUID:never-$i\r\nSUMMARY:Never\r\nDTSTART;VALUE=DATE:20300107\r\nRRULE:FREQ=DAILY;INTERVAL=7;BYDAY=TU\r\nEND:VEVENT\r\n";
        }
        $utc = new \DateTimeZone('UTC');

        $this->expectTooComplex(static fn () => (new IcsOccurrenceReader(0.05))->read(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n{$events}END:VCALENDAR\r\n",
            $utc,
            new \DateTimeImmutable('2030-01-01', $utc),
            new \DateTimeImmutable('2031-01-01', $utc),
        ));
    }

    public function testBothModesRejectAFeedWithMoreStructureThanTheyParse(): void
    {
        $content = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:wide\r\nDTSTART:20300107T100000Z\r\n"
            .str_repeat("X:1\r\n", IcsOccurrenceReader::MAX_STRUCTURE_ELEMENTS)
            ."END:VEVENT\r\nEND:VCALENDAR\r\n";

        $this->expectTooComplex(static fn () => (new IcsOccurrenceReader())->readEvents($content, new \DateTimeZone('UTC')));
        $this->expectTooComplex(static fn () => self::readYear2030($content));
    }

    private function expectTooComplex(callable $read): void
    {
        try {
            self::withinSeconds($read);
            self::fail('Expected the feed to be rejected as too complex.');
        } catch (IcsFeedException $exception) {
            self::assertSame(IcsFeedFailure::TooComplex, $exception->failure);
        }
    }

    private static function readYear2030(string $content): \App\Dto\Ics\IcsReadResult
    {
        $utc = new \DateTimeZone('UTC');

        return (new IcsOccurrenceReader())->read(
            $content,
            $utc,
            new \DateTimeImmutable('2030-01-01', $utc),
            new \DateTimeImmutable('2031-01-01', $utc),
        );
    }

    /** One event starting Monday, 2030-01-07 10:00 UTC, with the given rule lines. */
    private static function singleEvent(string $rule): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:rule\r\nSUMMARY:Rule\r\n"
            ."DTSTART:20300107T100000Z\r\nDTEND:20300107T110000Z\r\n{$rule}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * Run a read that hangs without the reader's guards, so a regression ends
     * the test run within seconds instead of blocking it.
     *
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private static function withinSeconds(callable $read): mixed
    {
        $previous = (int) ini_get('max_execution_time');
        set_time_limit(10);

        try {
            return $read();
        } finally {
            set_time_limit($previous);
        }
    }
}
