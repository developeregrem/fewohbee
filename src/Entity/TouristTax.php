<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\PercentageBase;
use App\Entity\Enum\TaxCalculationMode;
use App\Entity\Translation\ContentTranslatable;
use App\Entity\Translation\ContentTranslationsTrait;
use App\Repository\TouristTaxRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: TouristTaxRepository::class)]
#[ORM\Table(name: 'tourist_taxes')]
class TouristTax implements ContentTranslatable
{
    use ContentTranslationsTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 100)]
    #[Assert\NotBlank]
    private string $name = '';

    /** @var Collection<int, Subsidiary> */
    #[ORM\ManyToMany(targetEntity: Subsidiary::class)]
    #[ORM\JoinTable(name: 'tourist_taxes_has_subsidiaries')]
    private Collection $subsidiaries;

    #[ORM\Column(name: 'valid_from', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(name: 'valid_to', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\ManyToOne(targetEntity: TaxRate::class)]
    #[ORM\JoinColumn(name: 'tax_rate_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?TaxRate $taxRate = null;

    #[ORM\ManyToOne(targetEntity: AccountingAccount::class)]
    #[ORM\JoinColumn(name: 'revenue_account_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?AccountingAccount $revenueAccount = null;

    #[ORM\Column(name: 'includes_vat', type: 'boolean', options: ['default' => true])]
    private bool $includesVat = true;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(name: 'applies_only_to_adult', type: 'boolean', options: ['default' => false])]
    private bool $appliesOnlyToAdult = false;

    #[ORM\Column(name: 'sort_order', type: 'integer', options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'calculation_mode', type: 'string', length: 32, enumType: TaxCalculationMode::class, options: ['default' => 'per_night_flat'])]
    private TaxCalculationMode $calculationMode = TaxCalculationMode::PER_NIGHT_FLAT;

    #[ORM\Column(name: 'percentage_rate', type: 'decimal', precision: 5, scale: 2, nullable: true)]
    private ?string $percentageRate = null;

    #[ORM\Column(name: 'percentage_base', type: 'string', length: 16, nullable: true, enumType: PercentageBase::class)]
    private ?PercentageBase $percentageBase = null;

    /** @var Collection<int, TouristTaxRate> */
    #[ORM\OneToMany(mappedBy: 'touristTax', targetEntity: TouristTaxRate::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $rates;

    public function __construct()
    {
        $this->subsidiaries = new ArrayCollection();
        $this->rates = new ArrayCollection();
    }

    public static function translatableFields(): array
    {
        return ['name'];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /** @return Collection<int, Subsidiary> */
    public function getSubsidiaries(): Collection
    {
        return $this->subsidiaries;
    }

    public function addSubsidiary(Subsidiary $s): self
    {
        if (!$this->subsidiaries->contains($s)) {
            $this->subsidiaries[] = $s;
        }

        return $this;
    }

    public function removeSubsidiary(Subsidiary $s): self
    {
        $this->subsidiaries->removeElement($s);

        return $this;
    }

    public function getValidFrom(): ?\DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function setValidFrom(?\DateTimeInterface $d): self
    {
        $this->validFrom = null === $d || $d instanceof \DateTimeImmutable ? $d : \DateTimeImmutable::createFromInterface($d);

        return $this;
    }

    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    public function setValidTo(?\DateTimeInterface $d): self
    {
        $this->validTo = null === $d || $d instanceof \DateTimeImmutable ? $d : \DateTimeImmutable::createFromInterface($d);

        return $this;
    }

    public function getTaxRate(): ?TaxRate
    {
        return $this->taxRate;
    }

    public function setTaxRate(?TaxRate $tr): self
    {
        $this->taxRate = $tr;

        return $this;
    }

    public function getRevenueAccount(): ?AccountingAccount
    {
        return $this->revenueAccount;
    }

    public function setRevenueAccount(?AccountingAccount $a): self
    {
        $this->revenueAccount = $a;

        return $this;
    }

    public function isIncludesVat(): bool
    {
        return $this->includesVat;
    }

    public function setIncludesVat(bool $v): self
    {
        $this->includesVat = $v;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $v): self
    {
        $this->active = $v;

        return $this;
    }

    public function isAppliesOnlyToAdult(): bool
    {
        return $this->appliesOnlyToAdult;
    }

    public function setAppliesOnlyToAdult(bool $v): self
    {
        $this->appliesOnlyToAdult = $v;

        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $v): self
    {
        $this->sortOrder = $v;

        return $this;
    }

    /** @return Collection<int, TouristTaxRate> */
    public function getRates(): Collection
    {
        return $this->rates;
    }

    public function addRate(TouristTaxRate $r): self
    {
        if (!$this->rates->contains($r)) {
            $this->rates[] = $r;
            $r->setTouristTax($this);
        }

        return $this;
    }

    public function removeRate(TouristTaxRate $r): self
    {
        if ($this->rates->removeElement($r)) {
            if ($r->getTouristTax() === $this) {
                $r->setTouristTax(null);
            }
        }

        return $this;
    }

    public function getCalculationMode(): TaxCalculationMode
    {
        return $this->calculationMode;
    }

    public function setCalculationMode(TaxCalculationMode $m): self
    {
        $this->calculationMode = $m;

        return $this;
    }

    public function isPercentageMode(): bool
    {
        return $this->calculationMode->isPercentage();
    }

    public function getPercentageRate(): ?string
    {
        return $this->percentageRate;
    }

    public function setPercentageRate(?string $v): self
    {
        $this->percentageRate = $v;

        return $this;
    }

    public function getPercentageRateFloat(): ?float
    {
        return null === $this->percentageRate ? null : (float) $this->percentageRate;
    }

    public function getPercentageBase(): ?PercentageBase
    {
        return $this->percentageBase;
    }

    public function setPercentageBase(?PercentageBase $b): self
    {
        $this->percentageBase = $b;

        return $this;
    }

    public function isValidOn(\DateTimeInterface $date): bool
    {
        if (!$this->active) {
            return false;
        }
        if (null !== $this->validFrom && $date < $this->validFrom) {
            return false;
        }
        if (null !== $this->validTo && $date > $this->validTo) {
            return false;
        }

        return true;
    }
}
