<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: 'App\Repository\CashJournalEntryRepository')]
#[ORM\Table(name: '_legacy_cash_journal_entries')]
#[ORM\Index(name: 'IDX_E92E3C1DF3608108', columns: ['cash_journal_id'])]
class CashJournalEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;
    #[ORM\Column(type: 'decimal', precision: 13, scale: 2, nullable: true)]
    private $incomes;
    #[ORM\Column(type: 'decimal', precision: 13, scale: 2, nullable: true)]
    private $expenses;
    #[ORM\Column(type: 'decimal', precision: 13, scale: 2, nullable: true)]
    private $inventory;
    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    private $counterAccount;
    #[ORM\Column(type: 'string', length: 50, nullable: true)]
    private $invoiceNumber;
    #[ORM\Column(type: 'integer')]
    private $documentNumber;
    #[ORM\Column(type: 'date_immutable')]
    private ?\DateTimeImmutable $date = null;
    #[ORM\Column(type: 'text', length: 255, nullable: true)]
    private $remark;
    #[ORM\ManyToOne(targetEntity: CashJournal::class, inversedBy: 'cashJournalEntries')]
    private $cashJournal;

    /**
     * Get id.
     *
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Set incomes.
     *
     * @param string $incomes
     *
     * @return $this
     */
    public function setIncomes($incomes): static
    {
        $this->incomes = $incomes;

        return $this;
    }

    /**
     * Get incomes.
     *
     * @return string
     */
    public function getIncomes()
    {
        return $this->incomes;
    }

    /**
     * Set expenses.
     *
     * @param string $expenses
     *
     * @return $this
     */
    public function setExpenses($expenses): static
    {
        $this->expenses = $expenses;

        return $this;
    }

    /**
     * Get expenses.
     *
     * @return string
     */
    public function getExpenses()
    {
        return $this->expenses;
    }

    /**
     * Set counterAccount.
     *
     * @return $this
     */
    public function setCounterAccount(string $counterAccount): static
    {
        $this->counterAccount = $counterAccount;

        return $this;
    }

    /**
     * Get counterAccount.
     */
    public function getCounterAccount(): ?string
    {
        return $this->counterAccount;
    }

    /**
     * Set invoiceNumber.
     *
     * @return $this
     */
    public function setInvoiceNumber(string $invoiceNumber): static
    {
        $this->invoiceNumber = $invoiceNumber;

        return $this;
    }

    /**
     * Get invoiceNumber.
     */
    public function getInvoiceNumber(): ?string
    {
        return $this->invoiceNumber;
    }

    /**
     * Set documentNumber.
     *
     * @return $this
     */
    public function setDocumentNumber(int $documentNumber): static
    {
        $this->documentNumber = $documentNumber;

        return $this;
    }

    /**
     * Get documentNumber.
     */
    public function getDocumentNumber(): int
    {
        return $this->documentNumber;
    }

    /**
     * Set date.
     *
     * @return $this
     */
    public function setDate(\DateTimeInterface $date): static
    {
        $this->date = $date instanceof \DateTimeImmutable ? $date : \DateTimeImmutable::createFromInterface($date);

        return $this;
    }

    /**
     * Get date.
     */
    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    /**
     * Set remark.
     *
     * @return $this
     */
    public function setRemark(string $remark): static
    {
        $this->remark = $remark;

        return $this;
    }

    /**
     * Get remark.
     */
    public function getRemark(): ?string
    {
        return $this->remark;
    }

    /**
     * Set cashJournal.
     *
     * @return $this
     */
    public function setCashJournal(?CashJournal $cashJournal = null): static
    {
        $this->cashJournal = $cashJournal;

        return $this;
    }

    /**
     * Get cashJournal.
     */
    public function getCashJournal(): CashJournal
    {
        return $this->cashJournal;
    }

    /**
     * Set inventory.
     *
     * @param string $inventory
     *
     * @return $this
     */
    public function setInventory($inventory): static
    {
        $this->inventory = $inventory;

        return $this;
    }

    /**
     * Get incomes formatted.
     */
    public function getIncomesF(): string
    {
        return number_format((float) $this->incomes, 2, ',', '.');
    }

    /**
     * Get expenses formatted.
     */
    public function getExpensesF(): string
    {
        return number_format((float) $this->expenses, 2, ',', '.');
    }

    /**
     * Get inventory formatted.
     *
     * @return string
     */
    public function getInventory()
    {
        return $this->inventory;
    }

    public function getInventoryF(): string
    {
        return number_format((float) $this->inventory, 2, ',', '.');
    }

    /**
     * Get documentNumber formatted.
     */
    public function getDocumentNumberF(): string
    {
        return sprintf('%04d', $this->documentNumber);
    }
}
