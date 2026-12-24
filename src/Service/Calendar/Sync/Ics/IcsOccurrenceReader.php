<?php

declare(strict_types=1);

namespace App\Service\Calendar\Sync\Ics;

use App\Dto\Ics\IcsOccurrence;
use App\Dto\Ics\IcsReadResult;
use App\Exception\IcsFeedException;
use App\Exception\IcsFeedFailure;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Document;
use Sabre\VObject\Node;
use Sabre\VObject\Property\ICalendar\DateTime as DateTimeProperty;
use Sabre\VObject\Property\ICalendar\Recur;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\EventIterator;

/**
 * Reads ICS feeds with Sabre and exposes library-independent event occurrences.
 *
 * Recurring events can either be expanded inside a bounded window for custom
 * calendars or read once as their raw master VEVENT for reservation portal feeds.
 * A feed is untrusted input, so its structure is bounded before Sabre parses it
 * and its rules, instances and expansion time are bounded while Sabre expands it.
 */
class IcsOccurrenceReader
{
    /**
     * Upper bound on instances one recurring VEVENT may contribute.
     *
     * An event exceeding the cap is discarded whole so an untrusted hourly
     * recurrence cannot create thousands of database rows.
     */
    public const MAX_OCCURRENCES_PER_EVENT = 1000;

    /** Upper bound on instances a whole feed may contribute; beyond it the feed is rejected. */
    public const MAX_OCCURRENCES_PER_FEED = 20000;

    /**
     * Upper bound on lines plus parameters, counted before Sabre parses a feed.
     *
     * Sabre keeps about one kilobyte per line or parameter in memory. A real
     * 2 MB feed holds about 80,000 of them, while a feed of tiny lines within
     * the same size would need several hundred megabytes.
     */
    public const MAX_STRUCTURE_ELEMENTS = 100000;

    /** Seconds the expansion of one feed may take before the feed is rejected. */
    public const EXPANSION_TIME_LIMIT_SECONDS = 20.0;

    /**
     * Distinct entries one BY... list of a rule may hold. Sabre checks every
     * entry for each month it walks and does not validate lists such as
     * BYMONTHDAY: 2,000 entries that never match cost 14 seconds per instance.
     */
    private const MAX_RULE_LIST_ENTRIES = 100;

    /** Frequencies Sabre implements; SECONDLY and MINUTELY rules never advance. */
    private const SUPPORTED_FREQUENCIES = ['HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /** Rule parts Sabre matches as unpadded number strings, with their valid range. */
    private const NUMBER_PARTS = ['BYHOUR' => [0, 23], 'BYMONTH' => [1, 12]];

    public function __construct(
        private readonly float $expansionTimeLimitSeconds = self::EXPANSION_TIME_LIMIT_SECONDS,
    ) {
    }

    public function isValidCalendar(string $content): bool
    {
        return str_contains($content, 'BEGIN:VCALENDAR') && str_contains($content, 'END:VCALENDAR');
    }

    /**
     * Read every raw VEVENT exactly once without expanding RRULE or RDATE.
     *
     * This mode preserves the reservation portal import contract: channel
     * managers publish one VEVENT per booking and recurrence rules are ignored.
     * Recurring stays, such as a weekly guest from a personal calendar, belong
     * in read(), which bounds the expansion; the import would then need one
     * reservation per instance instead of one per UID.
     *
     * @throws IcsFeedException                when the feed holds too much structure to parse
     * @throws \Sabre\VObject\ParseException when the feed is structurally unreadable
     */
    public function readEvents(string $content, \DateTimeZone $zone): IcsReadResult
    {
        $calendar = $this->parse($content);
        $events = $calendar->VEVENT ?? [];
        $occurrences = [];
        $skipped = 0;

        foreach ($events as $event) {
            try {
                // Sabre computes the next instance as soon as an iterator exists,
                // and some rules make that loop forever. The rules are ignored
                // here anyway, so Sabre never sees them.
                $iterator = new EventIterator([$this->withoutRecurrence($event)], null, $zone);
                $occurrences[] = $this->createOccurrence(
                    $iterator,
                    trim((string) ($event->UID ?? '')),
                    $zone,
                );
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        return new IcsReadResult($occurrences, $skipped, count($events));
    }

    /**
     * Expand every occurrence starting inside the half-open window [$from, $to).
     *
     * @throws IcsFeedException                when the feed exceeds its structure, instance or time budget
     * @throws \Sabre\VObject\ParseException when the feed is structurally unreadable
     */
    public function read(
        string $content,
        \DateTimeZone $zone,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): IcsReadResult {
        $calendar = $this->parse($content);
        $events = $calendar->VEVENT ?? [];
        $deadline = (int) hrtime(true) + (int) ($this->expansionTimeLimitSeconds * 1_000_000_000);

        // Recurrence overrides are separate VEVENTs sharing one UID. Grouping
        // them lets Sabre place a moved occurrence at its effective date. The
        // groups are built in one pass: Sabre's own lookup by UID scans the
        // whole calendar again for every UID.
        $groups = [];
        $withoutUid = [];
        foreach ($events as $event) {
            $uid = trim((string) ($event->UID ?? ''));
            if ('' === $uid) {
                $withoutUid[] = $event;
                continue;
            }
            $groups[$uid][] = $event;
        }

        $occurrences = [];
        $skipped = 0;

        foreach ($groups as $uid => $groupEvents) {
            $this->expand($groupEvents, (string) $uid, $zone, $from, $to, $deadline, $occurrences, $skipped);
        }

        // UID-less events cannot carry reliable recurrence overrides and are
        // intentionally evaluated independently.
        foreach ($withoutUid as $event) {
            $this->expand([$event], '', $zone, $from, $to, $deadline, $occurrences, $skipped);
        }
        $this->assertWithinBudget($deadline, $occurrences);

        return new IcsReadResult($occurrences, $skipped, count($events));
    }

    /**
     * Parse a feed unless it holds more lines and parameters than it may be parsed with.
     *
     * @return Document<Node>|null
     *
     * @throws IcsFeedException                when the feed holds too much structure
     * @throws \Sabre\VObject\ParseException when the feed is structurally unreadable
     */
    private function parse(string $content): ?Document
    {
        // Counted on the raw text, before Sabre builds an object for each of them.
        if (substr_count($content, "\n") + substr_count($content, ';') > self::MAX_STRUCTURE_ELEMENTS) {
            throw new IcsFeedException(IcsFeedFailure::TooComplex);
        }

        return Reader::read($content, Reader::OPTION_FORGIVING);
    }

    /**
     * Copy an event without the properties that would make Sabre evaluate a recurrence.
     *
     * @param VEvent<Node> $event
     *
     * @return VEvent<Node>
     */
    private function withoutRecurrence(VEvent $event): VEvent
    {
        $copy = clone $event;
        unset($copy->RRULE, $copy->RDATE, $copy->EXDATE, $copy->EXRULE);

        return $copy;
    }

    /**
     * Expand one series - its master and the overrides sharing its UID - into the window.
     *
     * @param list<VEvent&\IteratorAggregate<mixed>> $events
     * @param list<IcsOccurrence>                   $occurrences
     *
     * @throws IcsFeedException when the feed already exceeds its instance or time budget
     */
    private function expand(
        array $events,
        string $uid,
        \DateTimeZone $zone,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        int $deadline,
        array &$occurrences,
        int &$skipped,
    ): void {
        $this->assertWithinBudget($deadline, $occurrences);

        try {
            foreach ($events as $event) {
                $this->normalizeRecurrence($event);
            }
            $iterator = new EventIterator($events, null, $zone);
        } catch (\Throwable) {
            ++$skipped;

            return;
        }

        $this->collect($iterator, $uid, $zone, $from, $to, $occurrences, $skipped);
    }

    /**
     * Reject a feed once it has produced too many instances or taken too long.
     *
     * Checked between series: a series whose rule passed normalizeRecurrence()
     * costs a few seconds at most, but a feed can hold thousands of them.
     *
     * @param list<IcsOccurrence> $occurrences
     *
     * @throws IcsFeedException
     */
    private function assertWithinBudget(int $deadline, array $occurrences): void
    {
        if (count($occurrences) > self::MAX_OCCURRENCES_PER_FEED || (int) hrtime(true) > $deadline) {
            throw new IcsFeedException(IcsFeedFailure::TooComplex);
        }
    }

    /**
     * Normalize the event's RRULE, or refuse a rule Sabre cannot evaluate safely.
     *
     * Sabre 5.0 loops forever or for minutes on some rules (sabre-io/vobject#839):
     * an hour outside 0-23, zero-padded hours and months, BYYEARDAY together with
     * BYDAY, frequencies below an hour and very long BY lists. Padded numbers
     * are valid iCalendar and are rewritten; any other such rule leaves the
     * event skipped instead of blocking the import.
     *
     * @param VEvent<Node> $event
     *
     * @throws \UnexpectedValueException when the rule cannot be evaluated safely
     */
    private function normalizeRecurrence(VEvent $event): void
    {
        foreach ($event->select('RRULE') as $rule) {
            if (!$rule instanceof Recur) {
                throw new \UnexpectedValueException('RRULE is not a recurrence rule.');
            }

            $parts = $rule->getParts();
            if (!in_array($parts['FREQ'] ?? null, self::SUPPORTED_FREQUENCIES, true)) {
                throw new \UnexpectedValueException('The recurrence frequency is not supported.');
            }
            if (isset($parts['BYYEARDAY'], $parts['BYDAY'])) {
                throw new \UnexpectedValueException('BYYEARDAY together with BYDAY is not supported.');
            }

            foreach ($parts as $name => $value) {
                if (!str_starts_with((string) $name, 'BY')) {
                    continue;
                }

                $values = array_map(strval(...), (array) $value);
                if (isset(self::NUMBER_PARTS[$name])) {
                    [$min, $max] = self::NUMBER_PARTS[$name];
                    foreach ($values as $index => $number) {
                        if (!ctype_digit($number) || (int) $number < $min || (int) $number > $max) {
                            throw new \UnexpectedValueException(sprintf('%s holds a value outside %d to %d.', $name, $min, $max));
                        }
                        $values[$index] = (string) (int) $number;
                    }
                }

                $values = array_values(array_unique($values));
                if (count($values) > self::MAX_RULE_LIST_ENTRIES) {
                    throw new \UnexpectedValueException(sprintf('%s holds too many values.', $name));
                }
                $parts[$name] = $values;
            }

            $rule->setParts($parts);
        }
    }

    /**
     * Collect all instances from one recurrence iterator inside the requested window.
     *
     * @param list<IcsOccurrence> $occurrences
     */
    private function collect(
        EventIterator $iterator,
        string $uid,
        \DateTimeZone $zone,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array &$occurrences,
        int &$skipped,
    ): void {
        $collected = [];

        try {
            $iterator->fastForward($from);

            while ($iterator->valid() && $iterator->getDtStart() < $to) {
                $collected[] = $this->createOccurrence($iterator, $uid, $zone);

                if (count($collected) > self::MAX_OCCURRENCES_PER_EVENT) {
                    ++$skipped;

                    return;
                }
                $iterator->next();
            }
        } catch (\Throwable) {
            // Recurrences are evaluated lazily. Instances collected before a
            // later invalid rule segment remain usable.
            ++$skipped;
        }

        foreach ($collected as $occurrence) {
            $occurrences[] = $occurrence;
        }
    }

    /**
     * Convert the iterator's current event into the shared plain-value DTO.
     *
     * @throws \UnexpectedValueException when Sabre yields no current DTSTART
     */
    private function createOccurrence(
        EventIterator $iterator,
        string $uid,
        \DateTimeZone $zone,
    ): IcsOccurrence {
        $event = $iterator->getEventObject();
        $start = $iterator->getDtStart();
        if (!$start instanceof \DateTimeImmutable) {
            throw new \UnexpectedValueException('VEVENT has no readable DTSTART.');
        }

        // Only an explicitly stated DTEND or DURATION is retained. Sabre
        // otherwise synthesizes an end equal to the start for timed events.
        $statesEnd = [] !== $event->select('DTEND') || [] !== $event->select('DURATION');
        $dtStart = $event->select('DTSTART')[0] ?? null;
        $allDay = !($dtStart instanceof DateTimeProperty && $dtStart->hasTime());
        $start = $start->setTimezone($zone);
        $end = $statesEnd ? $iterator->getDtEnd()?->setTimezone($zone) : null;

        return new IcsOccurrence(
            uid: $uid,
            summary: (string) ($event->SUMMARY ?? ''),
            description: (string) ($event->DESCRIPTION ?? ''),
            start: $start,
            end: $allDay && null !== $end ? $this->endOfAllDaySpan($start, $end) : $end,
            allDay: $allDay,
        );
    }

    /**
     * Re-anchor an all-day end on local midnight.
     *
     * Sabre adds the span as elapsed seconds, so a span crossing a daylight
     * saving switch ends one hour late in autumn and one hour early (on the
     * previous day) in spring. Counting whole days keeps the stated date.
     */
    private function endOfAllDaySpan(\DateTimeImmutable $start, \DateTimeImmutable $end): \DateTimeImmutable
    {
        $days = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 86400);

        return $start->setTime(0, 0)->modify(sprintf('%+d days', $days));
    }
}
