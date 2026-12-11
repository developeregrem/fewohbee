<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: 'App\Repository\PricePeriodRepository')]
class PricePeriod
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;
    /** @var \DateTimeImmutable|null */
    #[ORM\Column(type: 'date_immutable')]
    private ?\DateTimeInterface $start = null;
    /** @var \DateTimeImmutable|null */
    #[ORM\Column(type: 'date_immutable')]
    private ?\DateTimeInterface $end = null;
    /** Optional label, e.g. the event the period was created for. */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $description = null;
    #[ORM\ManyToOne(targetEntity: 'App\Entity\Price', inversedBy: 'pricePeriods')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Price $price = null;

    /** Normalize mutable dates stored by older versions in the session. */
    public function __wakeup(): void
    {
        if ($this->start instanceof \DateTime) {
            $this->start = \DateTimeImmutable::createFromMutable($this->start);
        }
        if ($this->end instanceof \DateTime) {
            $this->end = \DateTimeImmutable::createFromMutable($this->end);
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStart(): ?\DateTimeImmutable
    {
        return $this->start;
    }

    public function setStart(\DateTimeInterface $start): self
    {
        $this->start = $start instanceof \DateTimeImmutable ? $start : \DateTimeImmutable::createFromInterface($start);

        return $this;
    }

    public function getEnd(): ?\DateTimeImmutable
    {
        return $this->end;
    }

    public function setEnd(\DateTimeInterface $end): self
    {
        $this->end = $end instanceof \DateTimeImmutable ? $end : \DateTimeImmutable::createFromInterface($end);

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $description = null !== $description ? trim($description) : null;
        $this->description = '' === $description ? null : $description;

        return $this;
    }

    public function getPrice(): ?Price
    {
        return $this->price;
    }

    public function setPrice(?Price $price): self
    {
        $this->price = $price;

        return $this;
    }
}
