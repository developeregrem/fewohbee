<?php

declare(strict_types=1);

namespace App\Dto\BookingJournal\BankImport;

/**
 * Session-resident state of an in-progress bank statement import.
 *
 * Lives only in the Symfony session and is serialized as a plain array via
 * {@see toArray()} / {@see fromArray()} so the session storage stays simple
 * and fast (native file sessions, redis, etc.).
 *
 * The raw statement file itself is parsed once at upload and never persisted —
 * everything the UI needs sits in {@see $lines}.
 */
final class ImportState
{
    public const LINE_STATUS_PENDING = 'pending';
    public const LINE_STATUS_READY = 'ready';
    public const LINE_STATUS_IGNORED = 'ignored';
    public const LINE_STATUS_DUPLICATE = 'duplicate';

    /**
     * Re-derives a single line's status from its current flags. Lines flagged
     * as duplicate or ignored short-circuit; a line linked to the entries that
     * booked its payment is "ready" (committing it only records the link), and
     * one that may be booked already stays pending until the user has decided,
     * whatever a rule or the user filled in. Otherwise a line is "ready" once
     * a user can post it (complete splits, an auto-matched invoice on an
     * incoming line, or both account sides assigned).
     *
     * @param array<string, mixed> $line
     */
    public static function deriveLineStatus(array $line): string
    {
        if (true === ($line['isDuplicate'] ?? false) && true !== ($line['forceImportDuplicate'] ?? false)) {
            return self::LINE_STATUS_DUPLICATE;
        }

        if (true === ($line['isIgnored'] ?? false)) {
            return self::LINE_STATUS_IGNORED;
        }

        if ([] !== ($line['linkedEntryIds'] ?? [])) {
            return self::LINE_STATUS_READY;
        }

        if ([] !== ($line['matchedEntryIds'] ?? [])) {
            return self::LINE_STATUS_PENDING;
        }

        $hasSplits = self::splitsAreComplete($line['splits'] ?? []);
        $hasManualInvoiceNumber = '' !== trim((string) ($line['userInvoiceNumber'] ?? ''));
        $hasInvoiceAutoMatch = null !== ($line['matchedInvoiceId'] ?? null)
            && true === ($line['matchedInvoiceAmountMatches'] ?? false)
            && ((float) ($line['amount'] ?? 0)) >= 0.0
            && null !== ($line['userDebitAccountId'] ?? null)
            && !$hasManualInvoiceNumber;
        $hasAccounts = null !== ($line['userDebitAccountId'] ?? null)
                    && null !== ($line['userCreditAccountId'] ?? null);

        return ($hasSplits || $hasInvoiceAutoMatch || $hasAccounts) ? self::LINE_STATUS_READY : self::LINE_STATUS_PENDING;
    }

    /**
     * Whether the commit handles the line as the payment of a recognised invoice of ours: it re-dates
     * the invoice's entries or books them from the invoice, instead of using the line's own accounts.
     *
     * @param array<string, mixed> $line
     */
    public static function isPaymentOfMatchedInvoice(array $line): bool
    {
        return null !== ($line['matchedInvoiceId'] ?? null)
            && true === ($line['matchedInvoiceAmountMatches'] ?? false)
            && '' === trim((string) ($line['userInvoiceNumber'] ?? ''))
            && [] === ($line['splits'] ?? [])
            && null === ($line['appliedProposalId'] ?? null);
    }

    /**
     * Whether a line the user filled from a receipt proposal still needs manual input before it is
     * complete. For a split line: an account side missing on one of its splits (the per-split remark is
     * optional, like for the ready/pending status). For a single-position line: a missing account side
     * or an empty booking remark. Only meaningful once a proposal has been applied; returns false for
     * any other line. Drives the "details missing" markers in the preview and is deliberately
     * independent of the ready/pending status - a single-position line can be bookable yet miss a remark.
     *
     * @param array<string, mixed> $line
     */
    public static function appliedProposalNeedsInput(array $line): bool
    {
        if (null === ($line['appliedProposalId'] ?? null)) {
            return false;
        }

        if (self::appliedProposalSplitsIncomplete($line)) {
            return true;
        }

        $splits = $line['splits'] ?? [];
        if (is_array($splits) && [] !== $splits) {
            return false;
        }

        return self::appliedProposalRemarkMissing($line)
            || null === ($line['userDebitAccountId'] ?? null)
            || null === ($line['userCreditAccountId'] ?? null);
    }

    /**
     * Whether an applied proposal left the line's own booking remark empty, so the remark field needs
     * filling. Only for a single-position line: a split line keeps its remark per split, not on the
     * line, so its empty line remark is expected and not flagged here.
     *
     * @param array<string, mixed> $line
     */
    public static function appliedProposalRemarkMissing(array $line): bool
    {
        if (null === ($line['appliedProposalId'] ?? null)) {
            return false;
        }

        $splits = $line['splits'] ?? [];
        if (is_array($splits) && [] !== $splits) {
            return false;
        }

        return '' === trim((string) ($line['userRemark'] ?? ''));
    }

    /**
     * Whether an applied multi-position proposal has a split that still needs input: a missing account
     * side on any split. Points the user at the "split booking" control. This mirrors the account pair
     * {@see splitsAreComplete()} requires to post the line; the per-split remark is optional, so an
     * empty one is not flagged (it would wrongly flag an otherwise bookable line).
     *
     * @param array<string, mixed> $line
     */
    public static function appliedProposalSplitsIncomplete(array $line): bool
    {
        if (null === ($line['appliedProposalId'] ?? null)) {
            return false;
        }

        $splits = $line['splits'] ?? [];
        if (!is_array($splits) || [] === $splits) {
            return false;
        }

        foreach ($splits as $split) {
            if (!is_array($split)
                || null === ($split['debitAccountId'] ?? null)
                || null === ($split['creditAccountId'] ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a line's splits exist and every one of them can be posted: each split must have both an
     * account to debit and an account to credit. A single split position without a recognised account
     * (e.g. one line of a multi-position AI receipt whose account could not be resolved) makes the
     * whole line incomplete, so it must not count as ready.
     *
     * @param mixed $splits
     */
    private static function splitsAreComplete(mixed $splits): bool
    {
        if (!is_array($splits) || [] === $splits) {
            return false;
        }

        foreach ($splits as $split) {
            if (!is_array($split)
                || null === ($split['debitAccountId'] ?? null)
                || null === ($split['creditAccountId'] ?? null)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Walks all lines and re-derives their status. Called after the matchers
     * run on a freshly parsed import so the UI starts with consistent badges.
     */
    public function normalizeLineStatuses(): void
    {
        foreach ($this->lines as &$line) {
            // An invoice was matched but the amounts don't line up — the user
            // still has to confirm or correct, so we keep the line pending.
            if (null !== ($line['matchedInvoiceId'] ?? null)
                && true !== ($line['matchedInvoiceAmountMatches'] ?? false)
                && empty($line['splits'])
                && true !== ($line['isDuplicate'] ?? false)
                && true !== ($line['isIgnored'] ?? false)
                && empty($line['linkedEntryIds'])
            ) {
                $line['status'] = self::LINE_STATUS_PENDING;
                continue;
            }

            $line['status'] = self::deriveLineStatus($line);
        }
        unset($line);
    }

    /**
     * @return array{total: int, pending: int, ready: int, ignored: int, duplicate: int}
     */
    public function countByStatus(): array
    {
        $counts = ['total' => 0, 'pending' => 0, 'ready' => 0, 'ignored' => 0, 'duplicate' => 0];
        foreach ($this->lines as $line) {
            ++$counts['total'];
            $status = $line['status'] ?? self::LINE_STATUS_PENDING;
            if (isset($counts[$status])) {
                ++$counts[$status];
            }
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<string> $warnings
     */
    public function __construct(
        public string $sessionImportId,
        public int $bankAccountId,
        public string $fileFormat,
        public ?int $bankCsvProfileId,
        public string $originalFilename,
        public ?string $sourceIban,
        public ?string $periodFrom,
        public ?string $periodTo,
        public \DateTimeImmutable $createdAt,
        public array $lines = [],
        public array $warnings = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sessionImportId: (string) $data['sessionImportId'],
            bankAccountId: (int) $data['bankAccountId'],
            fileFormat: (string) $data['fileFormat'],
            bankCsvProfileId: isset($data['bankCsvProfileId']) ? (int) $data['bankCsvProfileId'] : null,
            originalFilename: (string) $data['originalFilename'],
            sourceIban: $data['sourceIban'] ?? null,
            periodFrom: $data['periodFrom'] ?? null,
            periodTo: $data['periodTo'] ?? null,
            createdAt: new \DateTimeImmutable((string) $data['createdAt']),
            lines: $data['lines'] ?? [],
            warnings: $data['warnings'] ?? [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sessionImportId'   => $this->sessionImportId,
            'bankAccountId'     => $this->bankAccountId,
            'fileFormat'        => $this->fileFormat,
            'bankCsvProfileId'  => $this->bankCsvProfileId,
            'originalFilename'  => $this->originalFilename,
            'sourceIban'        => $this->sourceIban,
            'periodFrom'        => $this->periodFrom,
            'periodTo'          => $this->periodTo,
            'createdAt'         => $this->createdAt->format(\DateTimeInterface::ATOM),
            'lines'             => $this->lines,
            'warnings'          => $this->warnings,
        ];
    }

    /**
     * Builds a fresh state from a {@see ParseResult}.
     */
    public static function fromParseResult(
        string $sessionImportId,
        int $bankAccountId,
        string $fileFormat,
        ?int $bankCsvProfileId,
        string $originalFilename,
        ParseResult $result,
    ): self {
        $lines = [];
        foreach ($result->lines as $idx => $dto) {
            $lines[] = [
                'idx'              => $idx,
                'bookDate'         => $dto->bookDate->format('Y-m-d'),
                'valueDate'        => $dto->valueDate->format('Y-m-d'),
                'amount'           => $dto->amount,
                'counterpartyName' => $dto->counterpartyName,
                'counterpartyIban' => $dto->counterpartyIban,
                'purpose'          => $dto->purpose,
                'endToEndId'       => $dto->endToEndId,
                'mandateReference' => $dto->mandateReference,
                'creditorId'       => $dto->creditorId,
                'fingerprint'      => $dto->fingerprint(),
                'status'           => self::LINE_STATUS_PENDING,
                'isIgnored'        => false,
                'isDuplicate'      => false,
                'wasIgnoredBefore' => false,
                'forceImportDuplicate' => false,
                'userDebitAccountId'  => null,
                'userCreditAccountId' => null,
                'userTaxRateId'    => null,
                'userRemark'       => null,
                'userInvoiceNumber' => null,
                'appliedRuleId'    => null,
                'matchedInvoiceId' => null,
                'matchedInvoiceNumber' => null,
                'matchedInvoiceAmountMatches' => false,
                'matchedProposalId' => null,
                'matchedProposalSupplier' => null,
                'matchedProposalLineCount' => 0,
                'appliedProposalId' => null,
                'appliedProposalAuto' => false,
                'matchedEntryIds'  => [],
                'linkedEntryIds'   => [],
                'dismissedEntryIds' => [],
                'splits'           => [],
            ];
        }

        return new self(
            sessionImportId: $sessionImportId,
            bankAccountId: $bankAccountId,
            fileFormat: $fileFormat,
            bankCsvProfileId: $bankCsvProfileId,
            originalFilename: $originalFilename,
            sourceIban: $result->sourceIban,
            periodFrom: $result->periodFrom?->format('Y-m-d'),
            periodTo: $result->periodTo?->format('Y-m-d'),
            createdAt: new \DateTimeImmutable(),
            lines: $lines,
            warnings: $result->warnings,
        );
    }
}
