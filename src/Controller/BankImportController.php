<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Attribute\ImportDraft;
use App\Dto\BookingJournal\BankImport\BankImportFormatChoice;
use App\Dto\BookingJournal\BankImport\ImportState;
use App\Dto\BookingJournal\BankImport\MultipleSourceAccountsException;
use App\Dto\BookingJournal\BankImport\ParseResult;
use App\Entity\AccountingAccount;
use App\Entity\BankCsvProfile;
use App\Entity\BankImportRule;
use App\Exception\BankImportEditException;
use App\Form\BankStatementUploadType;
use App\Repository\AccountingAccountRepository;
use App\Repository\BankStatementImportRepository;
use App\Repository\BookingEntryRepository;
use App\Repository\TaxRateRepository;
use App\Service\BookingJournal\BankImport\BankImportDraftStore;
use App\Service\BookingJournal\BankImport\BankImportLineEditor;
use App\Service\BookingJournal\BankImport\BankImportRuleMatcher;
use App\Service\BookingJournal\BankImport\BankStatementCommitter;
use App\Service\BookingJournal\BankImport\BankStatementDeduplicator;
use App\Service\BookingJournal\BankImport\BookedPaymentMatcher;
use App\Service\BookingJournal\BankImport\InvoiceMatcher;
use App\Service\BookingJournal\BankImport\ReceiptProposalMatcher;
use App\Repository\ReceiptProposalRepository;
use App\Service\BookingJournal\BankImport\Parser\BankStatementParserRegistry;
use App\Service\BookingJournal\BankImport\Parser\ParserInterface;
use App\Service\InvoiceNumberGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/journal/bank-import')]
#[IsGranted('ROLE_CASHJOURNAL')]
class BankImportController extends AbstractController
{
    #[Route('', name: 'bank_import.index', methods: ['GET'])]
    public function index(BankImportDraftStore $drafts, AccountingAccountRepository $accountRepo): Response
    {
        $form = $this->createForm(BankStatementUploadType::class, null, [
            'action' => $this->generateUrl('bank_import.upload'),
        ]);

        return $this->renderIndex($drafts, $accountRepo, $form);
    }

    #[Route('/upload', name: 'bank_import.upload', methods: ['POST'])]
    public function upload(
        Request $request,
        BankStatementParserRegistry $parsers,
        BankImportDraftStore $drafts,
        BankStatementDeduplicator $deduplicator,
        InvoiceMatcher $invoiceMatcher,
        BankImportRuleMatcher $ruleMatcher,
        BookedPaymentMatcher $bookedPaymentMatcher,
        ReceiptProposalMatcher $proposalMatcher,
        BankStatementImportRepository $statementImportRepo,
        AccountingAccountRepository $accountRepo,
        TranslatorInterface $translator,
    ): Response {
        $form = $this->createForm(BankStatementUploadType::class);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->addFlash('danger', 'accounting.bank_import.upload.flash.invalid');

            return $this->renderIndex($drafts, $accountRepo, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var AccountingAccount $bankAccount */
        $bankAccount = $form->get('bankAccount')->getData();
        /** @var BankImportFormatChoice $format */
        $format = $form->get('format')->getData();
        $formatKey = $format->formatKey;
        $profile = $format->profile;
        $files = $this->uploadedFiles($form->get('file')->getData());

        if ([] === $files) {
            $this->addFlash('danger', 'accounting.bank_import.upload.flash.invalid');

            return $this->redirectToRoute('bank_import.index');
        }

        $parser = $parsers->get($formatKey);
        if (!$parser->supportsMultipleFiles() && 1 !== count($files)) {
            $this->addFlash('danger', 'accounting.bank_import.upload.flash.csv_requires_single_file');

            return $this->redirectToRoute('bank_import.index');
        }

        try {
            $result = $this->parseUploadedFiles($files, $parser, $profile);
        } catch (MultipleSourceAccountsException) {
            $this->addFlash('danger', 'accounting.bank_import.parser.error.camt_multiple_accounts');

            return $this->redirectToRoute('bank_import.index');
        } catch (\Throwable $e) {
            $this->addFlash('danger', new TranslatableMessage('accounting.bank_import.upload.flash.parse_failed', [
                '%message%' => $e->getMessage(),
            ]));

            return $this->redirectToRoute('bank_import.index');
        }

        if ([] === $result->lines) {
            $this->addFlash('warning', 'accounting.bank_import.upload.flash.no_lines');

            return $this->redirectToRoute('bank_import.index');
        }

        $state = ImportState::fromParseResult(
            sessionImportId: '',
            bankAccountId: (int) $bankAccount->getId(),
            fileFormat: $formatKey,
            bankCsvProfileId: $profile?->getId(),
            originalFilename: $this->originalFilename($files, $translator),
            result: $result,
        );

        $this->appendOverlapWarnings($state, $bankAccount, $statementImportRepo, $translator);
        $this->prefillBankAccount($state, $bankAccount);
        $deduplicator->annotate($state, $bankAccount);
        $invoiceMatcher->annotate($state);
        $ruleMatcher->annotate($state, $bankAccount);
        // Before the receipts: a payment that is booked already must not be filled from one.
        $bookedPaymentMatcher->annotate($state, $bankAccount);
        $proposalMatcher->annotate($state, $bankAccount);
        $proposalMatcher->autoAssignUnambiguous($state, $bankAccount);
        $state->normalizeLineStatuses();

        $sessionImportId = $drafts->create($state);

        if (null !== $state->sourceIban && null !== $bankAccount->getIban()
            && $state->sourceIban !== $bankAccount->getIban()) {
            $this->addFlash('warning', new TranslatableMessage('accounting.bank_import.upload.flash.iban_mismatch', [
                '%file%' => $state->sourceIban,
                '%account%' => $bankAccount->getIban(),
            ]));
        }

        return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
    }

    /**
     * Renders the bank-import overview with either a fresh or submitted upload form.
     */
    private function renderIndex(
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        FormInterface $form,
        int $status = Response::HTTP_OK,
    ): Response {
        $accountsById = [];
        foreach ($accountRepo->findAll() as $account) {
            $accountsById[$account->getId()] = $account;
        }

        return $this->render('BookingJournal/BankImport/index.html.twig', [
            'drafts' => $drafts->list(),
            'accountsById' => $accountsById,
            'uploadForm' => $form,
        ], new Response(status: $status));
    }

    /**
     * @return list<UploadedFile>
     */
    private function uploadedFiles(mixed $data): array
    {
        if ($data instanceof UploadedFile) {
            return [$data];
        }
        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static fn (mixed $file): bool => $file instanceof UploadedFile));
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function parseUploadedFiles(array $files, ParserInterface $parser, ?BankCsvProfile $profile): ParseResult
    {
        if (1 === count($files)) {
            return $parser->parse(new \SplFileInfo($files[0]->getPathname()), $profile);
        }

        $results = [];
        foreach ($files as $file) {
            $results[] = $parser->parse(new \SplFileInfo($file->getPathname()), $profile);
        }

        return ParseResult::merge($results);
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function originalFilename(array $files, TranslatorInterface $translator): string
    {
        if (1 === count($files)) {
            return $files[0]->getClientOriginalName();
        }

        return $translator->trans('accounting.bank_import.upload.multiple_files_name', [
            '%count%' => count($files),
        ]);
    }

    #[Route('/{sessionImportId}', name: 'bank_import.preview', methods: ['GET'], requirements: ['sessionImportId' => '[0-9a-f-]{36}'])]
    public function preview(
        string $sessionImportId,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        TaxRateRepository $taxRateRepo,
        InvoiceNumberGenerator $numberGenerator,
        BookedPaymentMatcher $bookedPaymentMatcher,
        ReceiptProposalMatcher $proposalMatcher,
        BookingEntryRepository $entryRepo,
    ): Response {
        $state = $drafts->load($sessionImportId);
        if (null === $state) {
            $this->addFlash('warning', 'accounting.bank_import.draft.not_found');

            return $this->redirectToRoute('bank_import.index');
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            $drafts->discard($sessionImportId);
            $this->addFlash('danger', 'accounting.bank_import.draft.account_missing');

            return $this->redirectToRoute('bank_import.index');
        }

        // Look again for payments booked and receipts handed in after the upload, and drop matches
        // that were decided elsewhere. Accepted lines keep what they are; only the hints are refreshed.
        $state = $drafts->update($sessionImportId, static function (ImportState $state) use ($bookedPaymentMatcher, $proposalMatcher, $bankAccount): void {
            $bookedPaymentMatcher->annotate($state, $bankAccount);
            $proposalMatcher->annotate($state, $bankAccount);
        }) ?? $state;

        $bookedEntries = [];
        $entryIds = array_merge(...array_map(
            static fn (array $line): array => [...($line['matchedEntryIds'] ?? []), ...($line['linkedEntryIds'] ?? [])],
            $state->lines,
        ));
        foreach ([] !== $entryIds ? $entryRepo->findBy(['id' => $entryIds]) : [] as $entry) {
            $bookedEntries[(int) $entry->getId()] = $entry;
        }

        $activePreset = $bankAccount->getChartPreset();
        $accounts = $accountRepo->findAllOrdered($activePreset);
        $taxRates = $taxRateRepo->findValidAt(new \DateTimeImmutable(), $activePreset);

        $proposalFlags = [];
        foreach ($state->lines as $line) {
            $proposalFlags[(int) ($line['idx'] ?? 0)] = [
                'row' => ImportState::appliedProposalNeedsInput($line),
                'remark' => ImportState::appliedProposalRemarkMissing($line),
                'split' => ImportState::appliedProposalSplitsIncomplete($line),
            ];
        }

        return $this->render('BookingJournal/BankImport/preview.html.twig', [
            'state' => $state,
            'bankAccount' => $bankAccount,
            'counts' => $state->countByStatus(),
            'accounts' => $accounts,
            'taxRates' => $taxRates,
            'invoiceMatchingDisabled' => !$numberGenerator->hasConfiguredPattern(),
            'proposalFlags' => $proposalFlags,
            'bookedEntries' => $bookedEntries,
        ]);
    }

    #[Route('/{sessionImportId}/line/{idx}', name: 'bank_import.line.update', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function updateLine(
        int $idx,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
    ): JsonResponse {
        if (!isset($state->lines[$idx])) {
            throw BankImportEditException::lineNotFound();
        }

        $field = (string) $request->request->get('field');
        if (!\in_array($field, BankImportLineEditor::FIELDS, true)) {
            return new JsonResponse(['error' => 'unknown_field'], Response::HTTP_BAD_REQUEST);
        }
        $value = $request->request->get('value');

        $state = $drafts->update($state->sessionImportId, static function (ImportState $state) use ($idx, $field, $value): void {
            // Duplicates and linked lines are read-only — silently ignore the change.
            if (isset($state->lines[$idx]) && BankImportLineEditor::isEditable($state->lines[$idx])) {
                BankImportLineEditor::setField($state->lines[$idx], $field, $value);
            }
        }) ?? throw BankImportEditException::draftNotFound();

        return new JsonResponse([
            'status' => $state->lines[$idx]['status'],
            'counts' => $state->countByStatus(),
        ]);
    }

    #[Route('/{sessionImportId}/line/{idx}/split', name: 'bank_import.line.split', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function splitLine(
        int $idx,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
    ): JsonResponse {
        if (!isset($state->lines[$idx])) {
            throw BankImportEditException::lineNotFound();
        }

        if (true === ($state->lines[$idx]['isDuplicate'] ?? false)
            && true !== ($state->lines[$idx]['forceImportDuplicate'] ?? false)
        ) {
            throw BankImportEditException::lineReadonly();
        }

        $rawSplits = $request->request->all('splits');

        $splitCount = 0;
        $state = $drafts->update($state->sessionImportId, function (ImportState $state) use ($idx, $rawSplits, &$splitCount): void {
            $line = &$state->lines[$idx];
            $isOutgoing = ((float) ($line['amount'] ?? 0)) < 0.0;
            $splits = [];

            foreach ($rawSplits as $piece) {
                if (!is_array($piece)) {
                    continue;
                }

                $absAmount = abs((float) ($piece['amount'] ?? 0));
                if ($absAmount <= 0) {
                    continue;
                }
                $signed = $isOutgoing ? -$absAmount : $absAmount;

                $splits[] = [
                    'amount' => number_format($signed, 2, '.', ''),
                    'debitAccountId' => BankImportLineEditor::normalizeId($piece['debitAccountId'] ?? null),
                    'creditAccountId' => BankImportLineEditor::normalizeId($piece['creditAccountId'] ?? null),
                    'taxRateId' => BankImportLineEditor::normalizeId($piece['taxRateId'] ?? null),
                    'remark' => BankImportLineEditor::cleanRemark($piece['remark'] ?? null),
                ];
            }

            $line['splits'] = $splits;
            $line['status'] = ImportState::deriveLineStatus($line);
            unset($line);
            $splitCount = count($splits);
        }) ?? throw BankImportEditException::draftNotFound();

        return new JsonResponse([
            'status' => $state->lines[$idx]['status'],
            'splitCount' => $splitCount,
            'counts' => $state->countByStatus(),
        ]);
    }

    #[Route('/{sessionImportId}/line/{idx}/apply-proposal', name: 'bank_import.line.apply_proposal', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function applyProposal(
        string $sessionImportId,
        int $idx,
        Request $request,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        ReceiptProposalRepository $proposalRepo,
        ReceiptProposalMatcher $proposalMatcher,
    ): Response {
        if (!$this->isCsrfTokenValid('bank_import_line_'.$sessionImportId, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'flash.invalidtoken');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $state = $drafts->load($sessionImportId);
        if (null === $state) {
            $this->addFlash('warning', 'accounting.bank_import.draft.not_found');

            return $this->redirectToRoute('bank_import.index');
        }
        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            $drafts->discard($sessionImportId);
            $this->addFlash('danger', 'accounting.bank_import.draft.account_missing');

            return $this->redirectToRoute('bank_import.index');
        }

        $proposalId = $request->request->getInt('proposalId');
        $proposal = $proposalId > 0 ? $proposalRepo->find($proposalId) : null;

        if (null === $proposal || !$proposal->isOpen()) {
            $this->addFlash('warning', 'accounting.bank_import.preview.proposal.gone');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $drafts->update($sessionImportId, static function (ImportState $state) use ($idx, $proposal, $bankAccount, $proposalMatcher): void {
            if (isset($state->lines[$idx]) && BankImportLineEditor::isEditable($state->lines[$idx])) {
                $proposalMatcher->applyToLine($state->lines[$idx], $proposal, $bankAccount);
            }
        });

        $this->addFlash('success', 'accounting.bank_import.preview.proposal.applied');

        return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
    }

    #[Route('/{sessionImportId}/line/{idx}/detach-proposal', name: 'bank_import.line.detach_proposal', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function detachProposal(
        string $sessionImportId,
        int $idx,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankImportRuleMatcher $ruleMatcher,
    ): Response {
        if (!$this->isCsrfTokenValid('bank_import_line_'.$sessionImportId, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'flash.invalidtoken');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);

        $drafts->update($sessionImportId, static function (ImportState $state) use ($idx, $ruleMatcher, $bankAccount): void {
            if (!isset($state->lines[$idx])) {
                return;
            }

            ReceiptProposalMatcher::detach($state->lines[$idx]);
            // Detaching clears the whole line; re-run the import rules so the values a rule would have
            // set are restored instead of left blank, like the global "reapply rules" action.
            if (null !== $bankAccount) {
                $ruleMatcher->reapplyLine($state, $idx, $bankAccount);
            }
        }) ?? throw BankImportEditException::draftNotFound();

        $this->addFlash('success', 'accounting.bank_import.preview.proposal.detached');

        return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
    }

    /**
     * The user's answer to "is this payment booked already?": link the line to the entries, take the
     * link back, or book the line because it is a different payment.
     */
    #[Route('/{sessionImportId}/line/{idx}/booked-payment/{decision}', name: 'bank_import.line.booked_payment', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+', 'decision' => 'link|unlink|dismiss'])]
    public function decideBookedPayment(
        string $sessionImportId,
        int $idx,
        string $decision,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankImportRuleMatcher $ruleMatcher,
    ): Response {
        $bankAccount = $accountRepo->find($state->bankAccountId);
        // The entry the page showed: the question may have changed since, e.g. in another tab.
        $entryId = $request->request->getInt('entryId');

        $decided = false;
        $drafts->update($sessionImportId, static function (ImportState $state) use ($idx, $decision, $entryId, $ruleMatcher, $bankAccount, &$decided): void {
            if (!isset($state->lines[$idx])) {
                return;
            }
            $line = &$state->lines[$idx];
            $field = 'unlink' === $decision ? 'linkedEntryIds' : 'matchedEntryIds';
            if (!\in_array($entryId, $line[$field] ?? [], true)) {
                return;
            }

            // A receipt applied before the payment was booked elsewhere is released: it stays open.
            if ('link' === $decision && null !== ($line['appliedProposalId'] ?? null) && null !== $bankAccount) {
                ReceiptProposalMatcher::detach($line);
                $ruleMatcher->reapplyLine($state, $idx, $bankAccount);
            }
            match ($decision) {
                'link' => BookedPaymentMatcher::link($line),
                'unlink' => BookedPaymentMatcher::unlink($line),
                default => BookedPaymentMatcher::dismiss($line),
            };
            $decided = true;
        }) ?? throw BankImportEditException::draftNotFound();

        if (!$decided) {
            $this->addFlash('warning', 'accounting.bank_import.preview.booked.changed');
        }

        return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
    }

    #[Route('/{sessionImportId}/line/{idx}/rule', name: 'bank_import.line.save_rule', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function saveRuleFromLine(
        int $idx,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankImportRuleMatcher $ruleMatcher,
        EntityManagerInterface $em,
    ): JsonResponse {
        if (!isset($state->lines[$idx])) {
            throw BankImportEditException::lineNotFound();
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            return new JsonResponse(['error' => 'account_missing'], Response::HTTP_NOT_FOUND);
        }

        $name = trim((string) $request->request->get('name'));
        if ('' === $name) {
            return new JsonResponse(['error' => 'name_required'], Response::HTTP_BAD_REQUEST);
        }

        $conditions = $this->buildConditionsFromRequest($request, $state->lines[$idx]);
        if ([] === $conditions) {
            return new JsonResponse(['error' => 'condition_required'], Response::HTTP_BAD_REQUEST);
        }

        $action = $this->buildActionFromRequest($request);

        $rule = new BankImportRule();
        $rule->setName($name);
        $rule->setPriority((int) $request->request->get('priority', 50));
        $rule->setIsEnabled(true);
        $rule->setConditions($conditions);
        $rule->setAction($action);

        if ('1' === (string) $request->request->get('scopeToBankAccount')) {
            $rule->setBankAccount($bankAccount);
        }

        $em->persist($rule);
        $em->flush();

        // Re-run the rule matcher so the freshly saved rule is applied to all
        // remaining unassigned lines in this draft immediately.
        $state = $drafts->update($state->sessionImportId, static fn (ImportState $state) => $ruleMatcher->annotate($state, $bankAccount))
            ?? throw BankImportEditException::draftNotFound();

        return new JsonResponse([
            'ruleId' => $rule->getId(),
            'counts' => $state->countByStatus(),
        ]);
    }

    #[Route('/{sessionImportId}/line/{idx}/force-duplicate', name: 'bank_import.line.force_duplicate', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}', 'idx' => '\d+'])]
    public function forceDuplicateLine(
        string $sessionImportId,
        int $idx,
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankImportRuleMatcher $ruleMatcher,
    ): Response {
        if (!isset($state->lines[$idx])) {
            throw BankImportEditException::lineNotFound();
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            if (!$request->isXmlHttpRequest()) {
                $this->addFlash('danger', 'accounting.bank_import.draft.account_missing');

                return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
            }

            return new JsonResponse(['error' => 'account_missing'], Response::HTTP_NOT_FOUND);
        }

        if (true !== ($state->lines[$idx]['isDuplicate'] ?? false)) {
            if (!$request->isXmlHttpRequest()) {
                return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
            }

            return new JsonResponse(['error' => 'not_duplicate'], Response::HTTP_BAD_REQUEST);
        }

        $state = $drafts->update($sessionImportId, static function (ImportState $state) use ($idx, $bankAccount, $ruleMatcher): void {
            $state->lines[$idx]['forceImportDuplicate'] = true;
            $state->lines[$idx]['status'] = ImportState::deriveLineStatus($state->lines[$idx]);
            $ruleMatcher->annotateLine($state, $idx, $bankAccount);
        }) ?? throw BankImportEditException::draftNotFound();

        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        return new JsonResponse([
            'status' => $state->lines[$idx]['status'],
            'counts' => $state->countByStatus(),
        ]);
    }

    #[Route('/{sessionImportId}/bulk', name: 'bank_import.bulk', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}'])]
    public function bulkAction(
        Request $request,
        #[ImportDraft]
        ImportState $state,
        BankImportDraftStore $drafts,
    ): JsonResponse {
        $action = (string) $request->request->get('action');
        [$field, $value] = match ($action) {
            'ignore' => ['isIgnored', 1],
            'unignore' => ['isIgnored', 0],
            'assign_debit' => ['debitAccountId', $request->request->get('debitAccountId')],
            'assign_credit' => ['creditAccountId', $request->request->get('creditAccountId')],
            default => [null, null],
        };
        if (null === $field) {
            return new JsonResponse(['error' => 'unknown_action'], Response::HTTP_BAD_REQUEST);
        }
        $indices = $request->request->all('indices');
        $indices = array_map('intval', $indices);

        $touched = 0;
        $state = $drafts->update($state->sessionImportId, static function (ImportState $state) use ($indices, $field, $value, &$touched): void {
            foreach ($indices as $idx) {
                if (!isset($state->lines[$idx]) || !BankImportLineEditor::isEditable($state->lines[$idx])) {
                    continue;
                }
                BankImportLineEditor::setField($state->lines[$idx], $field, $value);
                ++$touched;
            }
        }) ?? throw BankImportEditException::draftNotFound();

        return new JsonResponse([
            'touched' => $touched,
            'counts' => $state->countByStatus(),
        ]);
    }

    #[Route('/{sessionImportId}/rules/reapply', name: 'bank_import.rules.reapply_preview', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}'])]
    public function reapplyRules(
        string $sessionImportId,
        Request $request,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankImportRuleMatcher $ruleMatcher,
    ): Response {
        if (!$this->isCsrfTokenValid('bank_import_line_'.$sessionImportId, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'flash.invalidtoken');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $state = $drafts->load($sessionImportId);
        if (null === $state) {
            $this->addFlash('warning', 'accounting.bank_import.draft.not_found');

            return $this->redirectToRoute('bank_import.index');
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            $drafts->discard($sessionImportId);
            $this->addFlash('danger', 'accounting.bank_import.draft.account_missing');

            return $this->redirectToRoute('bank_import.index');
        }

        $touched = 0;
        $drafts->update($sessionImportId, static function (ImportState $state) use ($ruleMatcher, $bankAccount, &$touched): void {
            $touched = $ruleMatcher->reapplyPreviouslyAppliedRules($state, $bankAccount);
        });

        $this->addFlash('success', new TranslatableMessage('accounting.bank_import.preview.reapply_rules.flash.done', [
            '%count%' => $touched,
        ]));

        return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
    }

    #[Route('/{sessionImportId}/commit', name: 'bank_import.commit', methods: ['POST'], requirements: ['sessionImportId' => '[0-9a-f-]{36}'])]
    public function commit(
        string $sessionImportId,
        Request $request,
        BankImportDraftStore $drafts,
        AccountingAccountRepository $accountRepo,
        BankStatementCommitter $committer,
        BookedPaymentMatcher $bookedPaymentMatcher,
    ): Response {
        if (!$this->isCsrfTokenValid('bank_import_line_'.$sessionImportId, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'flash.invalidtoken');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $state = $drafts->load($sessionImportId);
        if (null === $state) {
            $this->addFlash('warning', 'accounting.bank_import.draft.not_found');

            return $this->redirectToRoute('bank_import.index');
        }

        $bankAccount = $accountRepo->find($state->bankAccountId);
        if (null === $bankAccount) {
            $drafts->discard($sessionImportId);
            $this->addFlash('danger', 'accounting.bank_import.draft.account_missing');

            return $this->redirectToRoute('bank_import.index');
        }

        // The page may be older than the journal. Nothing is booked until the user has seen what changed.
        $changed = false;
        $state = $drafts->update($sessionImportId, static function (ImportState $state) use ($bookedPaymentMatcher, $bankAccount, &$changed): void {
            $changed = $bookedPaymentMatcher->recheckBeforeCommit($state, $bankAccount);
        }) ?? $state;
        if ($changed) {
            $this->addFlash('warning', 'accounting.bank_import.commit.flash.journal_changed');

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $user = $this->getUser();
        try {
            $result = $committer->commit($state, $bankAccount, $user instanceof \App\Entity\User ? $user : null);
        } catch (\Throwable $e) {
            $this->addFlash('danger', new TranslatableMessage('accounting.bank_import.commit.flash.failed', [
                '%message%' => $e->getMessage(),
            ]));

            return $this->redirectToRoute('bank_import.preview', ['sessionImportId' => $sessionImportId]);
        }

        $this->addFlash('success', new TranslatableMessage('accounting.bank_import.commit.flash.done', [
            '%committed%' => $result['committed'],
            '%ignored%' => $result['ignored'],
            '%duplicates%' => $result['duplicates'],
            '%redated%' => $result['redated'],
        ]));

        if ($result['linked'] > 0) {
            $this->addFlash('success', new TranslatableMessage('accounting.bank_import.commit.flash.linked', [
                '%count%' => $result['linked'],
            ]));
        }
        if ($result['linkConflicts'] > 0) {
            $this->addFlash('warning', new TranslatableMessage('accounting.bank_import.commit.flash.link_conflicts', [
                '%count%' => $result['linkConflicts'],
            ]));
        }
        if ($result['proposalConflicts'] > 0) {
            $this->addFlash('warning', new TranslatableMessage('accounting.bank_import.commit.flash.proposal_conflicts', [
                '%count%' => $result['proposalConflicts'],
            ]));
        }

        return $this->redirectToRoute('journal.overview');
    }

    #[Route('/{sessionImportId}/discard', name: 'bank_import.discard', methods: ['DELETE'], requirements: ['sessionImportId' => '[0-9a-f-]{36}'])]
    public function discard(
        string $sessionImportId,
        Request $request,
        BankImportDraftStore $drafts,
    ): Response {
        if (!$this->isCsrfTokenValid('delete'.$sessionImportId, $request->request->get('_token'))) {
            $this->addFlash('danger', 'flash.invalidtoken');

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $drafts->discard($sessionImportId);
        $this->addFlash('success', 'accounting.bank_import.draft.discarded');

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    /**
     * Builds rule conditions from the form. The user picks which fields of
     * the source line should become conditions; we copy the line's actual
     * values in and use sensible operators per field.
     *
     * @param array<string, mixed> $line
     *
     * @return list<array{field: string, operator: string, value: mixed}>
     */
    private function buildConditionsFromRequest(Request $request, array $line): array
    {
        $fields = $request->request->all('conditionFields');

        $conditions = [];
        foreach ($fields as $field) {
            switch ($field) {
                case BankImportRule::CONDITION_FIELD_COUNTERPARTY_NAME:
                    $value = trim((string) ($line['counterpartyName'] ?? ''));
                    if ('' !== $value) {
                        $conditions[] = ['field' => $field, 'operator' => BankImportRule::CONDITION_OP_CONTAINS, 'value' => $value];
                    }
                    break;
                case BankImportRule::CONDITION_FIELD_COUNTERPARTY_IBAN:
                    $value = trim((string) ($line['counterpartyIban'] ?? ''));
                    if ('' !== $value) {
                        $conditions[] = ['field' => $field, 'operator' => BankImportRule::CONDITION_OP_EQUALS, 'value' => $value];
                    }
                    break;
                case BankImportRule::CONDITION_FIELD_PURPOSE:
                    $needle = trim((string) $request->request->get('purposeContains', ''));
                    if ('' !== $needle) {
                        $conditions[] = ['field' => $field, 'operator' => BankImportRule::CONDITION_OP_CONTAINS, 'value' => $needle];
                    }
                    break;
                case BankImportRule::CONDITION_FIELD_DIRECTION:
                    $direction = ((float) ($line['amount'] ?? 0)) >= 0.0 ? 'in' : 'out';
                    $conditions[] = ['field' => $field, 'operator' => BankImportRule::CONDITION_OP_EQUALS, 'value' => $direction];
                    break;
            }
        }

        return $conditions;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildActionFromRequest(Request $request): array
    {
        $mode = (string) $request->request->get('actionMode', BankImportRule::ACTION_MODE_ASSIGN);

        if (BankImportRule::ACTION_MODE_IGNORE === $mode) {
            return ['mode' => BankImportRule::ACTION_MODE_IGNORE];
        }

        if (BankImportRule::ACTION_MODE_SPLIT === $mode) {
            $rawSplits = $request->request->all('splits');
            $splits = [];
            foreach ($rawSplits as $piece) {
                if (!is_array($piece)) {
                    continue;
                }

                $base = [
                    'debitAccountId' => BankImportLineEditor::normalizeId($piece['debitAccountId'] ?? null),
                    'creditAccountId' => BankImportLineEditor::normalizeId($piece['creditAccountId'] ?? null),
                    'taxRateId' => BankImportLineEditor::normalizeId($piece['taxRateId'] ?? null),
                    'remarkTemplate' => BankImportLineEditor::cleanRemark($piece['remark'] ?? null),
                ];

                if ('purpose_marker' === (string) ($piece['amountSource'] ?? '')) {
                    $marker = trim((string) ($piece['marker'] ?? ''));
                    if ('' === $marker) {
                        continue;
                    }

                    $splits[] = $base + [
                        'amountSource' => 'purpose_marker',
                        'marker' => mb_substr($marker, 0, 120),
                    ];
                    continue;
                }

                if ('purpose_regex' === (string) ($piece['amountSource'] ?? '')) {
                    $pattern = trim((string) ($piece['pattern'] ?? ''));
                    if ('' === $pattern) {
                        continue;
                    }

                    $splits[] = $base + [
                        'amountSource' => 'purpose_regex',
                        'pattern' => mb_substr($pattern, 0, 120),
                    ];
                    continue;
                }

                if ($this->truthy($piece['remainder'] ?? false)) {
                    $splits[] = $base + ['remainder' => true];
                    continue;
                }

                if (isset($piece['percent'])) {
                    $percent = abs((float) $piece['percent']);
                    if ($percent > 0) {
                        $splits[] = $base + ['percent' => round($percent, 4)];
                    }
                    continue;
                }

                $absAmount = abs((float) ($piece['amount'] ?? 0));
                if ($absAmount <= 0) {
                    continue;
                }
                $splits[] = $base + ['amount' => round($absAmount, 2)];
            }

            return [
                'mode' => BankImportRule::ACTION_MODE_SPLIT,
                'splits' => $splits,
                'invoiceNumberExtraction' => $this->buildInvoiceNumberExtractionFromRequest($request),
            ];
        }

        return [
            'mode' => BankImportRule::ACTION_MODE_ASSIGN,
            'debitAccountId' => BankImportLineEditor::normalizeId($request->request->get('debitAccountId')),
            'creditAccountId' => BankImportLineEditor::normalizeId($request->request->get('creditAccountId')),
            'taxRateId' => BankImportLineEditor::normalizeId($request->request->get('taxRateId')),
            'remarkTemplate' => BankImportLineEditor::cleanRemark($request->request->get('remarkTemplate')),
            'invoiceNumberExtraction' => $this->buildInvoiceNumberExtractionFromRequest($request),
        ];
    }

    /**
     * @return array{mode: string, marker?: string, pattern?: string}
     */
    private function buildInvoiceNumberExtractionFromRequest(Request $request): array
    {
        $mode = (string) $request->request->get('invoiceExtractionMode', 'none');
        if ('marker' === $mode) {
            $marker = trim((string) $request->request->get('invoiceExtractionMarker', ''));

            return '' === $marker
                ? ['mode' => 'none']
                : ['mode' => 'marker', 'marker' => mb_substr($marker, 0, 120)];
        }

        if ('regex' === $mode) {
            $pattern = trim((string) $request->request->get('invoiceExtractionRegex', ''));

            return '' === $pattern
                ? ['mode' => 'none']
                : ['mode' => 'regex', 'pattern' => mb_substr($pattern, 0, 255)];
        }

        return ['mode' => 'none'];
    }

    private function truthy(mixed $value): bool
    {
        return true === $value || 1 === $value || in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Pre-fills the bank account on the side of every line that the user
     * doesn't have to think about: debit for incoming amounts, credit for
     * outgoing. Rules and manual edits later are free to overwrite this.
     */
    private function prefillBankAccount(ImportState $state, AccountingAccount $bankAccount): void
    {
        $bankAccountId = (int) $bankAccount->getId();

        foreach ($state->lines as &$line) {
            if (((float) ($line['amount'] ?? 0)) >= 0.0) {
                $line['userDebitAccountId'] = $bankAccountId;
            } else {
                $line['userCreditAccountId'] = $bankAccountId;
            }
        }
    }

    private function appendOverlapWarnings(
        ImportState $state,
        AccountingAccount $bankAccount,
        BankStatementImportRepository $statementImportRepo,
        TranslatorInterface $translator,
    ): void {
        if (null === $state->periodFrom || null === $state->periodTo) {
            return;
        }

        try {
            $periodFrom = new \DateTime($state->periodFrom);
            $periodTo = new \DateTime($state->periodTo);
        } catch (\Throwable) {
            return;
        }

        $overlaps = $statementImportRepo->findOverlapping($bankAccount, $periodFrom, $periodTo);
        if ([] === $overlaps) {
            return;
        }

        $examples = [];
        foreach (array_slice($overlaps, 0, 3) as $import) {
            $from = $import->getPeriodFrom()?->format('d.m.Y') ?? '?';
            $to = $import->getPeriodTo()?->format('d.m.Y') ?? '?';
            $committedAt = $import->getCommittedAt()?->format('d.m.Y H:i') ?? '?';
            $examples[] = $translator->trans('accounting.bank_import.preview.overlap_warning.import', [
                '%from%' => $from,
                '%to%' => $to,
                '%committedAt%' => $committedAt,
                '%committed%' => $import->getLineCountCommitted(),
            ]);
        }

        $more = max(0, count($overlaps) - count($examples));
        $moreLabel = $more > 0
            ? $translator->trans('accounting.bank_import.preview.overlap_warning.more', ['%count%' => $more])
            : '';
        $state->warnings[] = $translator->trans('accounting.bank_import.preview.overlap_warning.message', [
            '%from%' => $periodFrom->format('d.m.Y'),
            '%to%' => $periodTo->format('d.m.Y'),
            '%count%' => count($overlaps),
            '%imports%' => implode('; ', $examples),
            '%more%' => $moreLabel,
        ]);
    }
}
