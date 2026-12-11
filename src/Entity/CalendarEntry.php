<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CalendarEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A single dated entry within a Calendar (waste collection day, vacation
 * period, event, ...). Generalizes what used to be WasteCollectionDate.
 */
#[ORM\Entity(repositoryClass: CalendarEntryRepository::class)]
#[ORM\Table(name: 'calendar_entry')]
#[ORM\Index(name: 'idx_calendar_entry_date', columns: ['date'])]
#[ORM\Index(name: 'idx_calendar_entry_source', columns: ['calendar_id', 'source_uid'])]
class CalendarEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Calendar::class, inversedBy: 'entries')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Calendar $calendar;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    /**
     * Start time of day, or null for an all-day entry.
     *
     * Deliberately a separate column instead of widening `date` to DATETIME:
     * every consumer keys days by Y-m-d - sync reconciliation, the reservation
     * table decorations, the reminder query - and each would have to strip a
     * time component it never asked for. Null is what "all day" means, which
     * is also what every entry written before this field existed already says.
     */
    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $time = null;

    /**
     * End time of day, or null when the entry has no defined end.
     *
     * On an entry spanning several days the start time sits on the first day
     * and the end time on the last, with the days between carrying neither -
     * they genuinely run all day. That keeps one row per day (see $date) while
     * still letting the last day say when the event stops, instead of showing
     * nothing at all and leaving the reader to guess.
     *
     * A value of 00:00 means midnight *closing* the day, not opening it - see
     * CalendarEntryTimeRules, which is where that rule lives for the import,
     * the form and the validation alike.
     */
    #[ORM\Column(name: 'end_time', type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endTime = null;

    /** Free-text label, e.g. "Restmüll", "Sommerferien", "Wartung Heizung". */
    #[ORM\Column(type: Types::STRING, length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $title;

    /**
     * Identifies the source event this entry came from - the ICS UID,
     * prefixed with the calendar id so the same UID in two feeds can't
     * collide. Null for manually created entries.
     *
     * Deliberately carries no date: a multi-day or recurring source event
     * owns several entries under one sourceUid, and re-syncing reconciles
     * that whole set against the source (see CalendarEntrySyncService), so
     * moving an occurrence updates its entry instead of orphaning it and
     * inserting a second one.
     */
    #[ORM\Column(name: 'source_uid', type: Types::STRING, length: 255, nullable: true)]
    private ?string $sourceUid = null;

    /**
     * Set once staff acknowledges the day-before reminder for this date -
     * only relevant when the owning Calendar has requiresConfirmation set.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    /** Who acknowledged the reminder. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $confirmedBy = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCalendar(): Calendar
    {
        return $this->calendar;
    }

    public function setCalendar(Calendar $calendar): self
    {
        $this->calendar = $calendar;

        return $this;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(\DateTimeImmutable $date): self
    {
        $this->date = $date;

        return $this;
    }

    public function getTime(): ?\DateTimeImmutable
    {
        return $this->time;
    }

    public function setTime(?\DateTimeImmutable $time): self
    {
        $this->time = $time;

        return $this;
    }

    public function getEndTime(): ?\DateTimeImmutable
    {
        return $this->endTime;
    }

    public function setEndTime(?\DateTimeImmutable $endTime): self
    {
        $this->endTime = $endTime;

        return $this;
    }

    /** False for an all-day entry, which is the default and the only kind that existed before. */
    public function hasTime(): bool
    {
        return null !== $this->time || null !== $this->endTime;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getSourceUid(): ?string
    {
        return $this->sourceUid;
    }

    public function setSourceUid(?string $sourceUid): self
    {
        $this->sourceUid = $sourceUid;

        return $this;
    }

    /**
     * Whether this entry was created through the manual "+ new entry" form
     * rather than an ICS sync - see the sourceUid doc comment above. The
     * calendar's hasIcsSource() alone isn't enough to tell: a calendar with
     * a configured URL can still have manually added entries alongside the
     * synced ones.
     */
    public function isManuallyCreated(): bool
    {
        return null === $this->sourceUid;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function setConfirmedAt(?\DateTimeInterface $confirmedAt): self
    {
        $this->confirmedAt = null === $confirmedAt || $confirmedAt instanceof \DateTimeImmutable ? $confirmedAt : \DateTimeImmutable::createFromInterface($confirmedAt);

        return $this;
    }

    public function getConfirmedBy(): ?User
    {
        return $this->confirmedBy;
    }

    public function setConfirmedBy(?User $confirmedBy): self
    {
        $this->confirmedBy = $confirmedBy;

        return $this;
    }

    public function isConfirmed(): bool
    {
        return null !== $this->confirmedAt;
    }

    public function needsConfirmation(): bool
    {
        return $this->calendar->isRequiresConfirmation() && !$this->isConfirmed();
    }
}
