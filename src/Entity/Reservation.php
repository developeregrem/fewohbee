<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\InvoiceStatus;
use App\Entity\Enum\PaymentCollection;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: 'App\Repository\ReservationRepository')]
#[ORM\Table(name: 'reservations')]
#[ORM\Index(name: 'idx_uuid', columns: ['uuid'])]
#[ORM\Index(name: 'idx_booking_group_uuid', columns: ['booking_group_uuid'])]
#[ORM\Index(name: 'idx_reservation_start_date', columns: ['start_date'])]
#[ORM\Index(name: 'idx_reservation_end_date', columns: ['end_date'])]
#[ORM\Index(name: 'idx_reservations_ref_uid', columns: ['ref_uid'])]
class Reservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private int|string|null $id = null;
    #[ORM\Column(name: 'start_date', type: 'date_immutable')]
    private ?\DateTimeImmutable $startDate = null;
    #[ORM\Column(name: 'end_date', type: 'date_immutable')]
    private ?\DateTimeImmutable $endDate = null;
    #[ORM\Column(type: 'smallint')]
    private ?int $persons = null;
    #[ORM\Column(name: 'option_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $optionDate = null;
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $remark = null;
    #[ORM\Column(name: 'reservation_date', type: 'datetime_immutable')]
    private ?\DateTimeImmutable $reservationDate = null;
    /** @var Collection<int, Invoice> */
    #[ORM\ManyToMany(targetEntity: Invoice::class, inversedBy: 'reservations')]
    #[ORM\JoinTable(name: 'reservations_has_invoices')]
    private Collection $invoices;
    #[ORM\ManyToOne(targetEntity: Appartment::class, inversedBy: 'reservations')]
    private ?Appartment $appartment = null;
    /** @var Collection<int, Customer> */
    #[ORM\ManyToMany(targetEntity: Customer::class, inversedBy: 'reservations')]
    #[ORM\JoinTable(name: 'reservations_has_customers')]
    private Collection $customers;
    #[ORM\ManyToOne(targetEntity: Customer::class, inversedBy: 'bookedReservations')]
    private ?Customer $booker = null;
    /** @var Collection<int, RegistrationBookEntry> */
    #[ORM\OneToMany(targetEntity: RegistrationBookEntry::class, mappedBy: 'reservation')]
    private Collection $registrationBookEntries;
    #[ORM\ManyToOne(targetEntity: ReservationOrigin::class, inversedBy: 'reservations')]
    private ?ReservationOrigin $reservationOrigin = null;

    /**
     * The portal's commission as it stood when this reservation was booked, in
     * percent. Pinned from the origin rather than read from it later: the origin
     * carries the rate that applies today, so a contract renegotiated in between
     * would otherwise be applied to bookings it never covered.
     *
     * Null means no rate is recorded for this booking - either it predates the
     * pinning, or its origin carried no fees at the time. Both fall back to the
     * origin, so a house that sets its rates up after the fact still gets them
     * applied. A rate the origin does carry is pinned as it is, an explicit zero
     * included.
     */
    #[ORM\Column(name: 'commission_percent', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $commissionPercent = null;

    /** The portal's payment fee when this reservation was booked; see commission. */
    #[ORM\Column(name: 'payment_fee_percent', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $paymentFeePercent = null;

    /**
     * Who collected the payment for this booking, pinned from the origin the
     * same way the two rates are - a portal that switches to collecting
     * payments itself must not change what happened to bookings settled before.
     *
     * Null where nothing is recorded: bookings that predate the column, any
     * without an origin, and any whose origin charged no fee when it was
     * assigned - the same bookings whose rates are left open. Those fall back to
     * the origin, which answers for the house where there is none.
     */
    #[ORM\Column(name: 'payment_collection', type: 'string', length: 16, enumType: PaymentCollection::class, nullable: true)]
    private ?PaymentCollection $paymentCollection = null;

    /**
     * Who collected the tourist tax for this booking, pinned like the payment
     * above and for the same reason. Asked separately because the answers
     * differ: a portal can settle the stay while the tax is paid on arrival.
     *
     * Null where nothing is recorded, in the same cases as the payment above,
     * which then falls back to the origin.
     */
    #[ORM\Column(name: 'tourist_tax_collection', type: 'string', length: 16, enumType: PaymentCollection::class, nullable: true)]
    private ?PaymentCollection $touristTaxCollection = null;
    /** @var Collection<int, Correspondence> */
    #[ORM\OneToMany(targetEntity: Correspondence::class, mappedBy: 'reservation', cascade: ['remove'])]
    private Collection $correspondences;
    /** @var Collection<int, Price> */
    #[ORM\ManyToMany(targetEntity: Price::class)]
    #[ORM\OrderBy(['description' => \SortDirection::Ascending, 'id' => \SortDirection::Ascending])]
    private Collection $prices;
    #[ORM\ManyToOne(targetEntity: ReservationStatus::class, inversedBy: 'reservations')]
    #[ORM\JoinColumn(nullable: false)]
    private ?ReservationStatus $reservationStatus = null;
    #[ORM\Column(type: 'uuid', unique: true)]
    private ?Uuid $uuid = null;

    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?Uuid $bookingGroupUuid = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $refUid = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isConflict = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isConflictIgnored = false;

    #[ORM\ManyToOne(targetEntity: CalendarSyncImport::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?CalendarSyncImport $calendarSyncImport = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $arrivalTime = null;

    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $departureTime = null;

    /**
     * Map of guest counts per GuestCategory id: {guestCategoryId: count}.
     * Authoritative source for the personal composition of a reservation.
     * `persons` is the derived sum of categories with isCountedInOccupancy=true.
     *
     * @var array<int, int>
     */
    #[ORM\Column(name: 'guest_counts', type: 'json')]
    private array $guestCounts = [];

    #[ORM\Column(name: 'kurtaxe_waived', type: 'boolean', options: ['default' => false])]
    private bool $kurtaxeWaived = false;

    /**
     * Explicit override that disables the "at least one adult" validation
     * for this booking (e.g. youth groups travelling without supervision).
     */
    #[ORM\Column(name: 'adult_rule_override', type: 'boolean', options: ['default' => false])]
    private bool $adultRuleOverride = false;

    /**
     * The price promised to the guest, so later changes to the price list do not reach this
     * booking. Format and meaning: {@see \App\Dto\Pricing\PricePromise}. Null for bookings that
     * predate promises and have not been backfilled yet; they are priced from the current rows.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'price_promise', type: Types::JSON, nullable: true)]
    private ?array $pricePromise = null;

    public function __construct()
    {
        $this->reservationDate = new \DateTimeImmutable('now');
        $this->registrationBookEntries = new ArrayCollection();
        $this->customers = new ArrayCollection();
        $this->correspondences = new ArrayCollection();
        $this->invoices = new ArrayCollection();
        $this->prices = new ArrayCollection();
    }

    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function getStartDate(): \DateTimeImmutable
    {
        return $this->startDate;
    }

    /** The stored, exclusive end, for calculating. What people read or type is getVisibleEndDate(). */
    public function getEndDate(): \DateTimeImmutable
    {
        return $this->endDate;
    }

    /**
     * The end as people read and type it: the departure day, for an event its last day. Anything
     * calculating with nights or availability keeps to the stored getEndDate().
     */
    public function getVisibleEndDate(): \DateTimeImmutable
    {
        return $this->isEventSpace() ? $this->getLastDay() : $this->endDate;
    }

    public function getPersons(): int
    {
        return $this->persons;
    }

    public function getOptionDate(): ?\DateTimeImmutable
    {
        return $this->optionDate;
    }

    public function getRemark(): ?string
    {
        return $this->remark;
    }

    public function getRemarkF(): string
    {
        return nl2br($this->remark ?? '');
    }

    public function getReservationDate(): \DateTimeImmutable
    {
        return $this->reservationDate;
    }

    public function getAppartment(): ?Appartment
    {
        return $this->appartment;
    }

    /** True when the booked room is an event space: the reservation then counts days, not nights. */
    public function isEventSpace(): bool
    {
        return true === $this->appartment?->isEventSpace();
    }

    /**
     * The last day of an event: the stored end is the day after it, so "Saturday to Saturday"
     * is stored as Saturday to Sunday. Never before the start, also for same-day entries.
     */
    public function getLastDay(): \DateTimeImmutable
    {
        $lastDay = $this->endDate->modify('-1 day');

        return $lastDay < $this->startDate ? $this->startDate : $lastDay;
    }

    public function setId(int|string $id): void
    {
        $this->id = $id;
    }

    public function setStartDate(\DateTimeInterface $startDate): void
    {
        $this->startDate = $startDate instanceof \DateTimeImmutable ? $startDate : \DateTimeImmutable::createFromInterface($startDate);
    }

    public function setEndDate(\DateTimeInterface $endDate): void
    {
        $this->endDate = $endDate instanceof \DateTimeImmutable ? $endDate : \DateTimeImmutable::createFromInterface($endDate);
    }

    public function setPersons(int $persons): void
    {
        $this->persons = $persons;
    }

    public function setOptionDate(?\DateTimeInterface $optionDate): void
    {
        $this->optionDate = null === $optionDate || $optionDate instanceof \DateTimeImmutable ? $optionDate : \DateTimeImmutable::createFromInterface($optionDate);
    }

    public function setRemark(?string $remark): void
    {
        $this->remark = $remark;
    }

    public function setReservationDate(\DateTimeInterface $reservationDate): void
    {
        $this->reservationDate = $reservationDate instanceof \DateTimeImmutable ? $reservationDate : \DateTimeImmutable::createFromInterface($reservationDate);
    }

    public function setAppartment(?Appartment $appartment): void
    {
        $this->appartment = $appartment;
    }

    /** @param Collection<int, Customer> $customers */
    public function setCustomers(Collection $customers): void
    {
        $this->customers = $customers;
    }

    /** @param Collection<int, RegistrationBookEntry> $registrationBookEntries */
    public function setRegistrationBookEntries(Collection $registrationBookEntries): void
    {
        $this->registrationBookEntries = $registrationBookEntries;
    }

    public function addRegistrationBookEntry(RegistrationBookEntry $registrationBookEntry): static
    {
        $this->registrationBookEntries[] = $registrationBookEntry;

        return $this;
    }

    public function removeRegistrationBookEntry(RegistrationBookEntry $registrationBookEntry): void
    {
        $this->registrationBookEntries->removeElement($registrationBookEntry);
    }

    public function addCustomer(Customer $customers): static
    {
        $this->customers[] = $customers;

        return $this;
    }

    public function removeCustomer(Customer $customers): void
    {
        $this->customers->removeElement($customers);
    }

    /** @return Collection<int, Customer> */
    public function getCustomers(): Collection
    {
        return $this->customers;
    }

    /** @return Collection<int, RegistrationBookEntry> */
    public function getRegistrationBookEntries(): Collection
    {
        return $this->registrationBookEntries;
    }

    public function setBooker(?Customer $booker = null): static
    {
        $this->booker = $booker;

        return $this;
    }

    public function getBooker(): ?Customer
    {
        return $this->booker;
    }

    public function getAmount(): int
    {
        $interval = $this->startDate->diff($this->endDate);

        return max(1, (int) $interval->format('%a'));
    }

    public function setReservationOrigin(?ReservationOrigin $reservationOrigin = null): static
    {
        // Pinned here rather than in each of the paths that create a reservation
        // - online booking, calendar import, the reservation form - because this
        // is the one place all of them pass through. Only on an actual change, so
        // re-saving an old reservation does not quietly restamp it with today's
        // rates; Doctrine hydrates the property directly, so loading never does.
        if ($reservationOrigin !== $this->reservationOrigin) {
            $this->commissionPercent = $this->pinnedRate($reservationOrigin?->getCommissionPercent());
            $this->paymentFeePercent = $this->pinnedRate($reservationOrigin?->getPaymentFeePercent());
            // Who collects is pinned along with the rates, and like them only
            // where the origin charges a fee. Without one the origin is not
            // asked who collects and keeps its default of the house - an answer
            // nobody gave. Pinning it would leave a booking taken before the
            // fees were set up with the rates it falls back to, but without the
            // stay in the payment fee's base, and nothing would say so.
            $chargesFees = null !== $this->commissionPercent || null !== $this->paymentFeePercent;
            $this->paymentCollection = $chargesFees ? $reservationOrigin?->getPaymentCollection() : null;
            $this->touristTaxCollection = $chargesFees ? $reservationOrigin?->getTouristTaxCollection() : null;
        }

        $this->reservationOrigin = $reservationOrigin;

        return $this;
    }

    /**
     * The origin's rate as it is, or null where it carries none.
     *
     * Deliberately not pinned as a zero: an origin whose fees are configured only
     * after the first bookings have come in - the ordinary order of things when
     * setting this up - would otherwise leave those bookings on a rate of nothing
     * for good, with only a line in the workflow log to show for it. Null lets
     * them fall back to the origin until it has something to say.
     */
    private function pinnedRate(?string $rate): ?string
    {
        return null !== $rate && '' !== trim($rate) ? $rate : null;
    }

    /**
     * Portal commission that applied when this reservation was booked, null when
     * it was booked before rates were pinned.
     */
    public function getCommissionPercent(): ?string
    {
        return $this->commissionPercent;
    }

    public function setCommissionPercent(?string $commissionPercent): self
    {
        $this->commissionPercent = $commissionPercent;

        return $this;
    }

    /** Portal payment fee that applied when this reservation was booked; see commission. */
    public function getPaymentFeePercent(): ?string
    {
        return $this->paymentFeePercent;
    }

    public function setPaymentFeePercent(?string $paymentFeePercent): self
    {
        $this->paymentFeePercent = $paymentFeePercent;

        return $this;
    }

    /**
     * Who collected the payment for this booking, null when nothing was
     * recorded - then the origin answers, see the property.
     */
    public function getPaymentCollection(): ?PaymentCollection
    {
        return $this->paymentCollection;
    }

    public function setPaymentCollection(?PaymentCollection $paymentCollection): self
    {
        $this->paymentCollection = $paymentCollection;

        return $this;
    }

    /**
     * Who collected the tourist tax for this booking, null when nothing was
     * recorded - then the origin answers, see the property.
     */
    public function getTouristTaxCollection(): ?PaymentCollection
    {
        return $this->touristTaxCollection;
    }

    public function setTouristTaxCollection(?PaymentCollection $touristTaxCollection): self
    {
        $this->touristTaxCollection = $touristTaxCollection;

        return $this;
    }

    /**
     * Null for a booking that came in directly - the field is optional, and the
     * fee calculation leans on that.
     */
    public function getReservationOrigin(): ?ReservationOrigin
    {
        return $this->reservationOrigin;
    }

    public function addCorrespondence(Correspondence $correspondence): static
    {
        $this->correspondences[] = $correspondence;

        return $this;
    }

    public function removeCorrespondence(Correspondence $correspondence): void
    {
        $this->correspondences->removeElement($correspondence);
    }

    /** @return Collection<int, Correspondence> */
    public function getCorrespondences(): Collection
    {
        return $this->correspondences;
    }

    public function addInvoice(Invoice $invoice): static
    {
        $this->invoices[] = $invoice;

        return $this;
    }

    public function removeInvoice(Invoice $invoice): void
    {
        $this->invoices->removeElement($invoice);
    }

    /** Whether an invoice that is not canceled states the price of this booking. */
    public function hasActiveInvoice(): bool
    {
        foreach ($this->invoices as $invoice) {
            if (InvoiceStatus::CANCELED !== InvoiceStatus::fromStatus($invoice->getStatus())) {
                return true;
            }
        }

        return false;
    }

    /** @return Collection<int, Invoice> */
    public function getInvoices(): Collection
    {
        return $this->invoices;
    }

    /**
     * @return Collection<int, Price>
     */
    public function getPrices(): Collection
    {
        return $this->prices;
    }

    public function addPrice(Price $price): self
    {
        if (!$this->prices->contains($price)) {
            $this->prices[] = $price;
        }

        return $this;
    }

    public function removePrice(Price $price): self
    {
        $this->prices->removeElement($price);

        return $this;
    }

    public function getReservationStatus(): ?ReservationStatus
    {
        return $this->reservationStatus;
    }

    public function setReservationStatus(?ReservationStatus $reservationStatus): self
    {
        $this->reservationStatus = $reservationStatus;

        return $this;
    }

    public function getUuid(): ?Uuid
    {
        return $this->uuid;
    }

    public function setUuid(Uuid $uuid): self
    {
        $this->uuid = $uuid;

        return $this;
    }

    public function getBookingGroupUuid(): ?Uuid
    {
        return $this->bookingGroupUuid;
    }

    public function setBookingGroupUuid(?Uuid $bookingGroupUuid): self
    {
        $this->bookingGroupUuid = $bookingGroupUuid;

        return $this;
    }

    /** Return the external reference UID for imported reservations. */
    public function getRefUid(): ?string
    {
        return $this->refUid;
    }

    /** Set the external reference UID for imported reservations. */
    public function setRefUid(?string $refUid): self
    {
        $this->refUid = $refUid;

        return $this;
    }

    /** Return whether this reservation is marked as a conflict. */
    public function isConflict(): bool
    {
        return $this->isConflict;
    }

    /** Mark this reservation as a conflict entry. */
    public function setIsConflict(bool $isConflict): self
    {
        $this->isConflict = $isConflict;

        return $this;
    }

    /** Return whether this conflict was intentionally ignored. */
    public function isConflictIgnored(): bool
    {
        return $this->isConflictIgnored;
    }

    /** Mark this conflict as ignored for future syncs. */
    public function setIsConflictIgnored(bool $isConflictIgnored): self
    {
        $this->isConflictIgnored = $isConflictIgnored;

        return $this;
    }

    /** Return the import configuration that created this reservation. */
    public function getCalendarSyncImport(): ?CalendarSyncImport
    {
        return $this->calendarSyncImport;
    }

    /** Link this reservation to its import configuration. */
    public function setCalendarSyncImport(?CalendarSyncImport $calendarSyncImport): self
    {
        $this->calendarSyncImport = $calendarSyncImport;

        return $this;
    }

    public function getArrivalTime(): ?\DateTimeImmutable
    {
        return $this->arrivalTime;
    }

    public function setArrivalTime(?\DateTimeInterface $arrivalTime): static
    {
        $this->arrivalTime = null === $arrivalTime || $arrivalTime instanceof \DateTimeImmutable ? $arrivalTime : \DateTimeImmutable::createFromInterface($arrivalTime);

        return $this;
    }

    public function getDepartureTime(): ?\DateTimeImmutable
    {
        return $this->departureTime;
    }

    public function setDepartureTime(?\DateTimeInterface $departureTime): static
    {
        $this->departureTime = null === $departureTime || $departureTime instanceof \DateTimeImmutable ? $departureTime : \DateTimeImmutable::createFromInterface($departureTime);

        return $this;
    }

    /** @return array<int, int> */
    public function getGuestCounts(): array
    {
        return $this->guestCounts;
    }

    /**
     * Normalize integer and numeric-string counts, discarding non-positive values.
     *
     * @param array<int, int|numeric-string> $guestCounts
     */
    public function setGuestCounts(array $guestCounts): self
    {
        $normalized = [];
        foreach ($guestCounts as $catId => $count) {
            $count = (int) $count;
            if ($count > 0) {
                $normalized[(int) $catId] = $count;
            }
        }
        $this->guestCounts = $normalized;

        return $this;
    }

    public function getCountForCategory(int $guestCategoryId): int
    {
        return (int) ($this->guestCounts[$guestCategoryId] ?? 0);
    }

    /**
     * Everyone staying, including guests not counted in the occupancy such as infants: the
     * number of people that can be registered as guests of the room. Reservations without
     * per-category counts fall back to the occupancy.
     */
    public function getTotalGuests(): int
    {
        return max(array_sum($this->guestCounts), $this->persons);
    }

    public function isKurtaxeWaived(): bool
    {
        return $this->kurtaxeWaived;
    }

    public function setKurtaxeWaived(bool $kurtaxeWaived): self
    {
        $this->kurtaxeWaived = $kurtaxeWaived;

        return $this;
    }

    public function isAdultRuleOverride(): bool
    {
        return $this->adultRuleOverride;
    }

    public function setAdultRuleOverride(bool $adultRuleOverride): self
    {
        $this->adultRuleOverride = $adultRuleOverride;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getPricePromise(): ?array
    {
        return $this->pricePromise;
    }

    /** @param array<string, mixed>|null $pricePromise */
    public function setPricePromise(?array $pricePromise): self
    {
        $this->pricePromise = $pricePromise;

        return $this;
    }
}
