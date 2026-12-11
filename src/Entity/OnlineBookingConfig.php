<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\PublicBookingMode;
use App\Entity\Enum\PublicBookingTheme;
use App\Entity\Translation\ContentTranslatable;
use App\Entity\Translation\ContentTranslationsTrait;
use App\Repository\OnlineBookingConfigRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: OnlineBookingConfigRepository::class)]
#[ORM\Table(name: 'online_booking_config')]
#[ORM\HasLifecycleCallbacks]
class OnlineBookingConfig implements ContentTranslatable
{
    use ContentTranslationsTrait;

    public const BOOKING_MODE_INQUIRY = 'INQUIRY';
    public const BOOKING_MODE_BOOKING = 'BOOKING';

    public const SUBSIDIARIES_MODE_ALL = 'ALL';
    public const SUBSIDIARIES_MODE_SELECTED = 'SELECTED';

    public const ROOMS_MODE_ALL = 'ALL';
    public const ROOMS_MODE_SELECTED = 'SELECTED';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $enabled = false;

    #[ORM\Column(type: Types::STRING, length: 20, options: ['default' => self::BOOKING_MODE_INQUIRY])]
    private string $bookingMode = self::BOOKING_MODE_INQUIRY;

    #[ORM\Column(type: Types::STRING, length: 20, options: ['default' => self::SUBSIDIARIES_MODE_ALL])]
    private string $subsidiariesMode = self::SUBSIDIARIES_MODE_ALL;

    /** @var int[] */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $selectedSubsidiaryIds = [];

    #[ORM\Column(type: Types::STRING, length: 20, options: ['default' => self::ROOMS_MODE_ALL])]
    private string $roomsMode = self::ROOMS_MODE_ALL;

    /** @var int[] */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $selectedRoomIds = [];

    #[ORM\Column(type: Types::STRING, length: 7, options: ['default' => '#1f6feb'])]
    #[Assert\Regex('/^#[0-9a-f]{6}$/i')]
    private string $themePrimaryColor = '#1f6feb';

    #[ORM\Column(type: Types::STRING, length: 7, nullable: true)]
    #[Assert\Regex('/^#[0-9a-f]{6}$/i')]
    private ?string $themeBackgroundColor = null;

    #[ORM\Column(type: Types::STRING, length: 20, enumType: PublicBookingTheme::class, options: ['default' => 'modern'])]
    private PublicBookingTheme $theme = PublicBookingTheme::MODERN;

    /** How guests find their stay: classic search or availability calendar. Calendar requires the modern theme. */
    #[ORM\Column(type: Types::STRING, length: 20, enumType: PublicBookingMode::class, options: ['default' => 'search'])]
    private PublicBookingMode $mode = PublicBookingMode::SEARCH;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $inquiryReservationStatusId = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $bookingReservationStatusId = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $reservationOriginId = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $paymentTerms = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $cancellationTerms = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $successMessageText = null;

    /**
     * Hint shown inside the empty comment field, e.g. asking for the planned arrival time.
     * Plain text: it is rendered as the textarea's placeholder attribute.
     */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $commentPlaceholder = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $customCss = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $bookingHorizonMonths = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $allowedEmbeddingOrigins = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->updatedAt = new \DateTimeImmutable('now');
    }

    public static function translatableFields(): array
    {
        return ['paymentTerms', 'cancellationTerms', 'successMessageText', 'commentPlaceholder'];
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable('now');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function getBookingMode(): string
    {
        return $this->bookingMode;
    }

    public function setBookingMode(string $bookingMode): self
    {
        $this->bookingMode = $bookingMode;

        return $this;
    }

    public function getSubsidiariesMode(): string
    {
        return $this->subsidiariesMode;
    }

    public function setSubsidiariesMode(string $subsidiariesMode): self
    {
        $this->subsidiariesMode = $subsidiariesMode;

        return $this;
    }

    /** @return int[] */
    public function getSelectedSubsidiaryIds(): array
    {
        return array_values(array_map('intval', $this->selectedSubsidiaryIds ?? []));
    }

    /** @param int[]|null $selectedSubsidiaryIds */
    public function setSelectedSubsidiaryIds(?array $selectedSubsidiaryIds): self
    {
        $this->selectedSubsidiaryIds = null === $selectedSubsidiaryIds
            ? []
            : array_values(array_unique(array_map('intval', $selectedSubsidiaryIds)));

        return $this;
    }

    public function getRoomsMode(): string
    {
        return $this->roomsMode;
    }

    public function setRoomsMode(string $roomsMode): self
    {
        $this->roomsMode = $roomsMode;

        return $this;
    }

    /** @return int[] */
    public function getSelectedRoomIds(): array
    {
        return array_values(array_map('intval', $this->selectedRoomIds ?? []));
    }

    /** @param int[]|null $selectedRoomIds */
    public function setSelectedRoomIds(?array $selectedRoomIds): self
    {
        $this->selectedRoomIds = null === $selectedRoomIds
            ? []
            : array_values(array_unique(array_map('intval', $selectedRoomIds)));

        return $this;
    }

    public function getThemePrimaryColor(): string
    {
        return $this->themePrimaryColor;
    }

    public function setThemePrimaryColor(string $themePrimaryColor): self
    {
        $this->themePrimaryColor = $themePrimaryColor;

        return $this;
    }

    public function getThemeBackgroundColor(): ?string
    {
        return $this->themeBackgroundColor;
    }

    public function setThemeBackgroundColor(?string $themeBackgroundColor): self
    {
        $this->themeBackgroundColor = $themeBackgroundColor ?: null;

        return $this;
    }

    public function getTheme(): PublicBookingTheme
    {
        return $this->theme;
    }

    public function setTheme(PublicBookingTheme $theme): self
    {
        $this->theme = $theme;

        return $this;
    }

    public function getMode(): PublicBookingMode
    {
        return $this->mode;
    }

    public function setMode(PublicBookingMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    /**
     * Whether the calendar entry point is actually in effect.
     *
     * The calendar relies on markup and styling that only the modern theme provides,
     * so a classic installation always falls back to the search.
     */
    public function isCalendarActive(): bool
    {
        return PublicBookingMode::CALENDAR === $this->mode && PublicBookingTheme::MODERN === $this->theme;
    }

    public function getInquiryReservationStatusId(): ?int
    {
        return $this->inquiryReservationStatusId;
    }

    public function setInquiryReservationStatusId(?int $inquiryReservationStatusId): self
    {
        $this->inquiryReservationStatusId = $inquiryReservationStatusId;

        return $this;
    }

    public function getBookingReservationStatusId(): ?int
    {
        return $this->bookingReservationStatusId;
    }

    public function setBookingReservationStatusId(?int $bookingReservationStatusId): self
    {
        $this->bookingReservationStatusId = $bookingReservationStatusId;

        return $this;
    }

    public function getReservationOriginId(): ?int
    {
        return $this->reservationOriginId;
    }

    public function setReservationOriginId(?int $reservationOriginId): self
    {
        $this->reservationOriginId = $reservationOriginId;

        return $this;
    }

    public function getPaymentTerms(): ?string
    {
        return $this->paymentTerms;
    }

    public function setPaymentTerms(?string $paymentTerms): self
    {
        $this->paymentTerms = '' === trim((string) $paymentTerms) ? null : $paymentTerms;

        return $this;
    }

    public function getCancellationTerms(): ?string
    {
        return $this->cancellationTerms;
    }

    public function setCancellationTerms(?string $cancellationTerms): self
    {
        $this->cancellationTerms = '' === trim((string) $cancellationTerms) ? null : $cancellationTerms;

        return $this;
    }

    public function getSuccessMessageText(): ?string
    {
        return $this->successMessageText;
    }

    public function setSuccessMessageText(?string $successMessageText): self
    {
        $this->successMessageText = '' === trim((string) $successMessageText) ? null : $successMessageText;

        return $this;
    }

    public function getCommentPlaceholder(): ?string
    {
        return $this->commentPlaceholder;
    }

    public function setCommentPlaceholder(?string $commentPlaceholder): self
    {
        $commentPlaceholder = trim((string) $commentPlaceholder);
        $this->commentPlaceholder = '' === $commentPlaceholder ? null : $commentPlaceholder;

        return $this;
    }

    public function getCustomCss(): ?string
    {
        return $this->customCss;
    }

    public function setCustomCss(?string $customCss): self
    {
        $this->customCss = '' === trim((string) $customCss) ? null : $customCss;

        return $this;
    }

    public function getBookingHorizonMonths(): ?int
    {
        return $this->bookingHorizonMonths;
    }

    public function setBookingHorizonMonths(?int $bookingHorizonMonths): self
    {
        $this->bookingHorizonMonths = $bookingHorizonMonths;

        return $this;
    }

    public function getAllowedEmbeddingOrigins(): ?string
    {
        return $this->allowedEmbeddingOrigins;
    }

    public function setAllowedEmbeddingOrigins(?string $allowedEmbeddingOrigins): self
    {
        $origins = $this->normalizeEmbeddingOrigins($allowedEmbeddingOrigins);
        $this->allowedEmbeddingOrigins = [] === $origins ? null : implode("\n", $origins);

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeInterface $updatedAt): self
    {
        $this->updatedAt = $updatedAt instanceof \DateTimeImmutable ? $updatedAt : \DateTimeImmutable::createFromInterface($updatedAt);

        return $this;
    }

    /** @return string[] */
    private function normalizeEmbeddingOrigins(?string $origins): array
    {
        $tokens = preg_split('/[\s,]+/', trim((string) $origins), -1, \PREG_SPLIT_NO_EMPTY);
        if (false === $tokens) {
            return [];
        }

        $normalized = [];
        foreach ($tokens as $token) {
            $normalized[] = $this->normalizeEmbeddingOrigin($token);
        }

        return array_values(array_unique(array_filter($normalized)));
    }

    private function normalizeEmbeddingOrigin(string $origin): string
    {
        $parts = parse_url($origin);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return $origin;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';

        return $scheme.'://'.$host.$port;
    }
}
