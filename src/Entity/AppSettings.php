<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\PriceRounding;
use App\Repository\AppSettingsRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: AppSettingsRepository::class)]
#[ORM\Table(name: 'app_settings')]
#[ORM\HasLifecycleCallbacks]
class AppSettings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(type: Types::STRING, length: 3, options: ['default' => 'EUR'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 3)]
    private string $currency = 'EUR';

    #[ORM\Column(type: Types::STRING, length: 5, options: ['default' => '€'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 5)]
    private string $currencySymbol = '€';

    #[ORM\Column(type: Types::STRING, length: 255, options: ['default' => 'Invoice-<number>'])]
    #[Assert\NotBlank]
    private string $invoiceFilenamePattern = 'Invoice-<number>';

    /**
     * Default invoice number range, e.g. '<year>-<number:4>'. Branches without their own
     * pattern use this one.
     *
     * Deliberately nullable with no default: null means "not configured", which keeps
     * existing installations on the previous behaviour of incrementing the most recent
     * number instead of forcing a format onto them during the upgrade.
     */
    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    private ?string $invoiceNumberPattern = null;

    /** @var string[] */
    #[ORM\Column(type: Types::JSON)]
    private array $customerSalutations = ['Ms', 'Mr', 'Family'];

    /**
     * Wording of the salutations in further guest languages, keyed by the stored salutation:
     * {"Frau": {"en": "Ms"}}. See GuestSalutations.
     *
     * @var array<string, array<string, string>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $customerSalutationTranslations = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Email]
    private ?string $notificationEmail = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Email]
    private ?string $mailFromEmail = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $mailFromName = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Email]
    private ?string $mailReturnPath = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $mailCopy = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $smtpHost = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    #[Assert\Range(min: 1, max: 65535)]
    private ?int $smtpPort = null;

    #[ORM\Column(type: Types::STRING, length: 20, nullable: true)]
    #[Assert\Choice(choices: ['none', 'starttls', 'ssl'])]
    private ?string $smtpEncryption = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $smtpUsername = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $smtpPasswordEncrypted = null;

    /** Administrator switch for AI assistants (MCP); only effective when MCP_ENABLED=true. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $mcpEnabled = false;

    /** Whether AI assistants may create reservations (additionally needs the reservations:write scope). */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $mcpWriteEnabled = false;

    /** Price rules lower a room price by at most this many percent in total (a negative number). */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => -30])]
    private int $priceChangeMinPercent = -30;

    /** Price rules raise a room price by at most this many percent in total. */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 50])]
    private int $priceChangeMaxPercent = 50;

    #[ORM\Column(type: Types::STRING, length: 10, enumType: PriceRounding::class, options: ['default' => 'whole'])]
    private PriceRounding $priceChangeRounding = PriceRounding::WHOLE;

    /**
     * Host names the MCP endpoint answers for (DNS rebinding protection), normalized by McpSettings.
     * Loopback names are always allowed on top.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $mcpAllowedHosts = null;

    /**
     * Address under which this installation is reachable from the internet, e.g.
     * "https://fewohbee.example.com", without trailing slash. Links handed to guests are built
     * from it, also when rendered by a cron job without a request. PUBLIC_BASE_URI overrides
     * it; PublicUrlService resolves the effective value.
     */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $publicBaseUrl = null;

    /**
     * Languages guests may choose on the public pages (online booking, online check-in), as
     * locale codes out of framework.enabled_locales. Null offers every enabled language, so a
     * language added to the application later shows up without touching the settings.
     * GuestLocaleService resolves the effective list.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $guestLocales = null;

    /**
     * Theme of the administration interface for every user without a choice of their own in
     * the profile (an id of ThemeRegistry).
     */
    #[ORM\Column(type: Types::STRING, length: 32, options: ['default' => 'fewohbee'])]
    private string $theme = 'fewohbee';

    /**
     * Mail the "Confirmation" button of the reservation dialog opens for editing; without one
     * there is no such button. Language variants follow the booker's language.
     */
    #[ORM\ManyToOne(targetEntity: Template::class)]
    #[ORM\JoinColumn(name: 'confirmation_template_id', nullable: true, onDelete: 'SET NULL')]
    private ?Template $confirmationTemplate = null;

    /**
     * PDF templates attached to that mail up front; the user can still remove them or add others.
     *
     * @var Collection<int, Template>
     */
    #[ORM\ManyToMany(targetEntity: Template::class)]
    #[ORM\JoinTable(name: 'app_settings_confirmation_attachments')]
    #[ORM\JoinColumn(name: 'app_settings_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'template_id', onDelete: 'CASCADE')]
    #[ORM\OrderBy(['name' => \SortDirection::Ascending])]
    private Collection $confirmationAttachments;

    /** Whether the confirmation button sends the mail right away instead of opening it for editing. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $confirmationSendImmediately = false;

    /**
     * Guided setup of a new installation (SetupChecklistService): the recommended steps the
     * operator skipped, as SetupStep values. Null once the setup is over, and in installations
     * that were there before it.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $setupSkippedSteps = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->confirmationAttachments = new ArrayCollection();
        $this->updatedAt = new \DateTimeImmutable('now');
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

    public function getConfirmationTemplate(): ?Template
    {
        return $this->confirmationTemplate;
    }

    public function setConfirmationTemplate(?Template $confirmationTemplate): self
    {
        $this->confirmationTemplate = $confirmationTemplate;

        return $this;
    }

    public function isConfirmationSendImmediately(): bool
    {
        return $this->confirmationSendImmediately;
    }

    public function setConfirmationSendImmediately(bool $confirmationSendImmediately): self
    {
        $this->confirmationSendImmediately = $confirmationSendImmediately;

        return $this;
    }

    /** @return Collection<int, Template> */
    public function getConfirmationAttachments(): Collection
    {
        return $this->confirmationAttachments;
    }

    public function addConfirmationAttachment(Template $template): self
    {
        if (!$this->confirmationAttachments->contains($template)) {
            $this->confirmationAttachments->add($template);
        }

        return $this;
    }

    public function removeConfirmationAttachment(Template $template): self
    {
        $this->confirmationAttachments->removeElement($template);

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): self
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCurrencySymbol(): string
    {
        return $this->currencySymbol;
    }

    public function setCurrencySymbol(string $currencySymbol): self
    {
        $this->currencySymbol = $currencySymbol;

        return $this;
    }

    public function getInvoiceFilenamePattern(): string
    {
        return $this->invoiceFilenamePattern;
    }

    public function setInvoiceFilenamePattern(string $invoiceFilenamePattern): self
    {
        $this->invoiceFilenamePattern = $invoiceFilenamePattern;

        return $this;
    }

    public function getInvoiceNumberPattern(): ?string
    {
        return $this->invoiceNumberPattern;
    }

    /**
     * An empty string is stored as null so "not configured" has exactly one
     * representation. Clearing the field reverts to the legacy increment behaviour.
     */
    public function setInvoiceNumberPattern(?string $invoiceNumberPattern): self
    {
        $invoiceNumberPattern = null === $invoiceNumberPattern ? null : trim($invoiceNumberPattern);
        $this->invoiceNumberPattern = '' === $invoiceNumberPattern ? null : $invoiceNumberPattern;

        return $this;
    }

    public function getTheme(): string
    {
        return $this->theme;
    }

    public function setTheme(string $theme): self
    {
        $this->theme = $theme;

        return $this;
    }

    /** @return list<string>|null */
    public function getGuestLocales(): ?array
    {
        return $this->guestLocales;
    }

    /** @param list<string>|null $guestLocales */
    public function setGuestLocales(?array $guestLocales): self
    {
        $this->guestLocales = null === $guestLocales ? null : array_values($guestLocales);

        return $this;
    }

    /** @return string[] */
    public function getCustomerSalutations(): array
    {
        return $this->customerSalutations;
    }

    /** @param string[] $customerSalutations */
    public function setCustomerSalutations(array $customerSalutations): self
    {
        $this->customerSalutations = array_values(array_map('trim', $customerSalutations));

        return $this;
    }

    /** @return array<string, array<string, string>> */
    public function getCustomerSalutationTranslations(): array
    {
        return $this->customerSalutationTranslations ?? [];
    }

    /** @param array<string, array<string, string>>|null $translations */
    public function setCustomerSalutationTranslations(?array $translations): self
    {
        $this->customerSalutationTranslations = [] === $translations ? null : $translations;

        return $this;
    }

    public function getNotificationEmail(): ?string
    {
        return $this->notificationEmail;
    }

    public function setNotificationEmail(?string $notificationEmail): self
    {
        $this->notificationEmail = (null !== $notificationEmail && '' === trim($notificationEmail)) ? null : $notificationEmail;

        return $this;
    }

    public function getMailFromEmail(): ?string
    {
        return $this->mailFromEmail;
    }

    public function setMailFromEmail(?string $mailFromEmail): self
    {
        $this->mailFromEmail = $this->normalizeNullableString($mailFromEmail);

        return $this;
    }

    public function getMailFromName(): ?string
    {
        return $this->mailFromName;
    }

    public function setMailFromName(?string $mailFromName): self
    {
        $this->mailFromName = $this->normalizeNullableString($mailFromName);

        return $this;
    }

    public function getMailReturnPath(): ?string
    {
        return $this->mailReturnPath;
    }

    public function setMailReturnPath(?string $mailReturnPath): self
    {
        $this->mailReturnPath = $this->normalizeNullableString($mailReturnPath);

        return $this;
    }

    public function isMcpEnabled(): bool
    {
        return $this->mcpEnabled;
    }

    public function setMcpEnabled(bool $mcpEnabled): self
    {
        $this->mcpEnabled = $mcpEnabled;

        return $this;
    }

    public function isMcpWriteEnabled(): bool
    {
        return $this->mcpWriteEnabled;
    }

    public function setMcpWriteEnabled(bool $mcpWriteEnabled): self
    {
        $this->mcpWriteEnabled = $mcpWriteEnabled;

        return $this;
    }

    /** @return list<string> */
    public function getMcpAllowedHosts(): array
    {
        return $this->mcpAllowedHosts ?? [];
    }

    /** @param list<string> $mcpAllowedHosts */
    public function setMcpAllowedHosts(array $mcpAllowedHosts): self
    {
        $this->mcpAllowedHosts = [] === $mcpAllowedHosts ? null : array_values($mcpAllowedHosts);

        return $this;
    }

    public function getMailCopy(): ?bool
    {
        return $this->mailCopy;
    }

    public function setMailCopy(?bool $mailCopy): self
    {
        $this->mailCopy = $mailCopy;

        return $this;
    }

    public function getSmtpHost(): ?string
    {
        return $this->smtpHost;
    }

    public function setSmtpHost(?string $smtpHost): self
    {
        $this->smtpHost = $this->normalizeNullableString($smtpHost);

        return $this;
    }

    public function getSmtpPort(): ?int
    {
        return $this->smtpPort;
    }

    public function setSmtpPort(?int $smtpPort): self
    {
        $this->smtpPort = $smtpPort;

        return $this;
    }

    public function getSmtpEncryption(): ?string
    {
        return $this->smtpEncryption;
    }

    public function setSmtpEncryption(?string $smtpEncryption): self
    {
        $this->smtpEncryption = $this->normalizeNullableString($smtpEncryption);

        return $this;
    }

    public function getSmtpUsername(): ?string
    {
        return $this->smtpUsername;
    }

    public function setSmtpUsername(?string $smtpUsername): self
    {
        $this->smtpUsername = $this->normalizeNullableString($smtpUsername);

        return $this;
    }

    public function getSmtpPasswordEncrypted(): ?string
    {
        return $this->smtpPasswordEncrypted;
    }

    public function setSmtpPasswordEncrypted(?string $smtpPasswordEncrypted): self
    {
        $this->smtpPasswordEncrypted = $this->normalizeNullableString($smtpPasswordEncrypted);

        return $this;
    }

    public function getPublicBaseUrl(): ?string
    {
        return $this->publicBaseUrl;
    }

    public function setPublicBaseUrl(?string $publicBaseUrl): self
    {
        $publicBaseUrl = $this->normalizeNullableString($publicBaseUrl);
        $this->publicBaseUrl = null === $publicBaseUrl ? null : rtrim($publicBaseUrl, '/');

        return $this;
    }

    public function getPriceChangeMinPercent(): int
    {
        return $this->priceChangeMinPercent;
    }

    public function getPriceChangeMaxPercent(): int
    {
        return $this->priceChangeMaxPercent;
    }

    /** The lower limit is at most zero, the upper at least zero. */
    public function setPriceChangeLimits(int $minPercent, int $maxPercent): self
    {
        if ($minPercent > 0 || $minPercent <= -100 || $maxPercent < 0 || $maxPercent > 500) {
            throw new \InvalidArgumentException('Price change limits must lie between -99 and 0, and 0 and 500 percent.');
        }
        $this->priceChangeMinPercent = $minPercent;
        $this->priceChangeMaxPercent = $maxPercent;

        return $this;
    }

    public function getPriceChangeRounding(): PriceRounding
    {
        return $this->priceChangeRounding;
    }

    public function setPriceChangeRounding(PriceRounding $rounding): self
    {
        $this->priceChangeRounding = $rounding;

        return $this;
    }

    /** @return list<string>|null */
    public function getSetupSkippedSteps(): ?array
    {
        return $this->setupSkippedSteps;
    }

    /** @param list<string>|null $steps */
    public function setSetupSkippedSteps(?array $steps): self
    {
        $this->setupSkippedSteps = $steps;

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

    private function normalizeNullableString(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $value = trim($value);

        return '' === $value ? null : $value;
    }
}
