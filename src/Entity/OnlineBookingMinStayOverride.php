<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OnlineBookingMinStayOverrideRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OnlineBookingMinStayOverrideRepository::class)]
#[ORM\Table(name: 'online_booking_min_stay_override')]
class OnlineBookingMinStayOverride
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: RoomCategory::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?RoomCategory $roomCategory = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private ?\DateTimeImmutable $endDate = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private ?int $minNights = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRoomCategory(): ?RoomCategory
    {
        return $this->roomCategory;
    }

    public function setRoomCategory(?RoomCategory $roomCategory): self
    {
        $this->roomCategory = $roomCategory;

        return $this;
    }

    public function getStartDate(): ?\DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(?\DateTimeInterface $startDate): self
    {
        $this->startDate = null === $startDate || $startDate instanceof \DateTimeImmutable ? $startDate : \DateTimeImmutable::createFromInterface($startDate);

        return $this;
    }

    public function getEndDate(): ?\DateTimeImmutable
    {
        return $this->endDate;
    }

    public function setEndDate(?\DateTimeInterface $endDate): self
    {
        $this->endDate = null === $endDate || $endDate instanceof \DateTimeImmutable ? $endDate : \DateTimeImmutable::createFromInterface($endDate);

        return $this;
    }

    public function getMinNights(): ?int
    {
        return $this->minNights;
    }

    public function setMinNights(?int $minNights): self
    {
        $this->minNights = $minNights;

        return $this;
    }
}
