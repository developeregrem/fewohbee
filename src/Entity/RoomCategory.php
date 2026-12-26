<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Attribute\TemplateIgnore;
use App\Entity\Enum\RoomCategoryKind;
use App\Entity\Translation\ContentTranslatable;
use App\Entity\Translation\ContentTranslationsTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: 'App\Repository\RoomCategoryRepository')]
class RoomCategory implements ContentTranslatable
{
    use ContentTranslationsTrait;

    public const ACRONYM_MAX_LENGTH = 5;

    public const MAX_BUFFER_NIGHTS = 2;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;
    #[ORM\Column(type: 'string', length: 255)]
    #[Assert\NotBlank]
    private ?string $name = null;
    /** @var Collection<int, Appartment> */
    #[ORM\OneToMany(targetEntity: 'App\Entity\Appartment', mappedBy: 'roomCategory')]
    private Collection $apartments;
    /** @var Collection<int, Price> */
    #[ORM\ManyToMany(targetEntity: 'App\Entity\Price', mappedBy: 'roomCategories')]
    private Collection $prices;
    #[ORM\Column(type: 'string', length: self::ACRONYM_MAX_LENGTH, nullable: true)]
    #[Assert\Length(max: self::ACRONYM_MAX_LENGTH)]
    private ?string $acronym = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $details = null;

    /** Accommodation (per night) or event space (per day), see RoomCategoryKind. */
    #[ORM\Column(type: 'string', length: 20, enumType: RoomCategoryKind::class, options: ['default' => 'accommodation'])]
    private RoomCategoryKind $kind = RoomCategoryKind::ACCOMMODATION;

    /** Standardized OTA room type code (e.g. "Double", "Twin", "Suite") — nullable, for future channel manager mapping */
    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    private ?string $otaRoomTypeCode = null;

    /**
     * Minimum number of full-fare guests for this room type before guest-category
     * price modifiers (child discounts etc.) take effect. The first N occupants are
     * always charged the regular per-head rate; modifiers only apply to guests beyond
     * this threshold. Adults always count as full-fare guests and fill these slots
     * first; remaining slots are filled by the lowest-discount (lowest sortOrder)
     * non-adult categories. 0 = no minimum (modifiers apply from the first guest).
     */
    #[ORM\Column(name: 'min_full_payers', type: 'integer', options: ['default' => 0])]
    #[Assert\GreaterThanOrEqual(0)]
    private int $minFullPayers = 0;

    /**
     * Nights a room of this category stays free before and after every reservation, so there is
     * time to prepare it: 1 rules out an arrival on the day another guest departs. It limits what
     * guests can book themselves; staff may still book back to back.
     */
    #[ORM\Column(name: 'buffer_nights', type: 'smallint', options: ['default' => 0])]
    private int $bufferNights = 0;

    /**
     * Assigned amenities (e.g. WiFi, parking) — displayed as icons on the public booking page
     *
     * @var Collection<int, Amenity>
     */
    #[ORM\ManyToMany(targetEntity: Amenity::class, inversedBy: 'roomCategories')]
    #[ORM\JoinTable(name: 'room_category_amenity')]
    #[ORM\OrderBy(['category' => \SortDirection::Ascending, 'sortOrder' => \SortDirection::Ascending])]
    private Collection $amenities;

    /**
     * Uploaded images for this category — shown as gallery/hero on the public booking page
     *
     * @var Collection<int, RoomCategoryImage>
     */
    #[ORM\OneToMany(targetEntity: RoomCategoryImage::class, mappedBy: 'roomCategory', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => \SortDirection::Ascending])]
    private Collection $images;

    public function __construct()
    {
        $this->apartments = new ArrayCollection();
        $this->prices = new ArrayCollection();
        $this->amenities = new ArrayCollection();
        $this->images = new ArrayCollection();
    }

    public static function translatableFields(): array
    {
        return ['name', 'details'];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /** Templates use isEventSpace(): an enum cannot be printed. */
    #[TemplateIgnore]
    public function getKind(): RoomCategoryKind
    {
        return $this->kind;
    }

    public function setKind(RoomCategoryKind $kind): self
    {
        $this->kind = $kind;

        return $this;
    }

    public function isEventSpace(): bool
    {
        return RoomCategoryKind::EVENT_SPACE === $this->kind;
    }

    public function getMinFullPayers(): int
    {
        return $this->minFullPayers;
    }

    public function setMinFullPayers(int $minFullPayers): self
    {
        $this->minFullPayers = max(0, $minFullPayers);

        return $this;
    }

    #[TemplateIgnore]
    public function getBufferNights(): int
    {
        return $this->bufferNights;
    }

    public function setBufferNights(int $bufferNights): self
    {
        $this->bufferNights = max(0, min(self::MAX_BUFFER_NIGHTS, $bufferNights));

        return $this;
    }

    /**
     * @return Collection<int, Appartment>
     */
    public function getApartments(): Collection
    {
        return $this->apartments;
    }

    public function addApartment(Appartment $apartment): self
    {
        if (!$this->apartments->contains($apartment)) {
            $this->apartments[] = $apartment;
            $apartment->setRoomCategory($this);
        }

        return $this;
    }

    public function removeApartment(Appartment $apartment): self
    {
        if ($this->apartments->contains($apartment)) {
            $this->apartments->removeElement($apartment);
            // set the owning side to null (unless already changed)
            if ($apartment->getRoomCategory() === $this) {
                $apartment->setRoomCategory(null);
            }
        }

        return $this;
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
            $price->addRoomCategory($this);
        }

        return $this;
    }

    public function removePrice(Price $price): self
    {
        if ($this->prices->contains($price)) {
            $this->prices->removeElement($price);
            $price->removeRoomCategory($this);
        }

        return $this;
    }

    public function getAcronym(): ?string
    {
        return $this->acronym;
    }

    public function setAcronym(?string $acronym): self
    {
        $this->acronym = $acronym;

        return $this;
    }

    public function getDetails(): ?string
    {
        return $this->details;
    }

    public function setDetails(?string $details): self
    {
        $this->details = '' === trim((string) $details) ? null : $details;

        return $this;
    }

    /** Returns the OTA room type code (e.g. "Double", "Twin", "Suite") for channel manager mapping */
    public function getOtaRoomTypeCode(): ?string
    {
        return $this->otaRoomTypeCode;
    }

    public function setOtaRoomTypeCode(?string $otaRoomTypeCode): self
    {
        $this->otaRoomTypeCode = $otaRoomTypeCode;

        return $this;
    }

    /**
     * Returns all amenities assigned to this category, ordered by group and sortOrder
     *
     * @return Collection<int, Amenity>
     */
    public function getAmenities(): Collection
    {
        return $this->amenities;
    }

    /** Assigns an amenity to this category (owning side of the ManyToMany) */
    public function addAmenity(Amenity $amenity): self
    {
        if (!$this->amenities->contains($amenity)) {
            $this->amenities[] = $amenity;
        }

        return $this;
    }

    /** Removes an amenity from this category */
    public function removeAmenity(Amenity $amenity): self
    {
        $this->amenities->removeElement($amenity);

        return $this;
    }

    /**
     * Returns all images for this category, ordered by sortOrder
     *
     * @return Collection<int, RoomCategoryImage>
     */
    public function getImages(): Collection
    {
        return $this->images;
    }

    /** Adds an image and sets the owning side (roomCategory) */
    public function addImage(RoomCategoryImage $image): self
    {
        if (!$this->images->contains($image)) {
            $this->images[] = $image;
            $image->setRoomCategory($this);
        }

        return $this;
    }

    /** Removes an image from this category (orphanRemoval deletes the DB record) */
    public function removeImage(RoomCategoryImage $image): self
    {
        $this->images->removeElement($image);

        return $this;
    }

    /** Returns the primary (hero) image, or the first image if none is marked as primary */
    public function getPrimaryImage(): ?RoomCategoryImage
    {
        foreach ($this->images as $image) {
            if ($image->isPrimary()) {
                return $image;
            }
        }

        return $this->images->first() ?: null;
    }
}
