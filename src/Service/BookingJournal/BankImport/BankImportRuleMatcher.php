<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

use App\Dto\BookingJournal\BankImport\ImportState;
use App\Entity\AccountingAccount;
use App\Entity\BankImportRule;
use App\Repository\BankImportRuleRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Walks the user's rule templates against every statement line in the draft
 * and applies the first matching rule (priority DESC, short-circuit on first
 * match — exactly like the Workflow engine).
 *
 * Lines that are protected duplicates or have been explicitly ignored are
 * skipped so we never overwrite stronger signals.
 */
final class BankImportRuleMatcher
{
    public function __construct(
        private readonly BankImportRuleRepository $ruleRepo,
        private readonly RuleConditionEvaluator $evaluator,
        private readonly RuleActionApplicator $applicator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function annotate(ImportState $state, AccountingAccount $bankAccount): void
    {
        $rules = $this->ruleRepo->findActiveForAccount($bankAccount);
        if ([] === $rules) {
            return;
        }

        foreach ($state->lines as &$line) {
            if ($this->isRuleExempt($line)) {
                continue;
            }

            $this->applyFirstMatchingRule($line, $rules, $state);
        }
        unset($line);
    }

    public function annotateLine(ImportState $state, int $idx, AccountingAccount $bankAccount): bool
    {
        if (!isset($state->lines[$idx])) {
            return false;
        }

        $line = &$state->lines[$idx];
        if ($this->isRuleExempt($line)) {
            unset($line);

            return false;
        }

        $rules = $this->ruleRepo->findActiveForAccount($bankAccount);
        $matched = $this->applyFirstMatchingRule($line, $rules, $state);
        unset($line);

        return $matched;
    }

    /**
     * Reset one line to the rule baseline - the bank account on the side its sign dictates, every other
     * rule-managed field cleared - and apply the first matching import rule to it. Used after a receipt
     * proposal is detached from the line, so the values an import rule would set are restored instead of
     * left blank. Values the user typed by hand before the proposal are not recoverable - no rule knows
     * them. A line no rule may fill (duplicate, ignored, still driven by a receipt) is left untouched.
     */
    public function reapplyLine(ImportState $state, int $idx, AccountingAccount $bankAccount): void
    {
        if (!isset($state->lines[$idx])) {
            return;
        }

        $line = &$state->lines[$idx];
        if ($this->isRuleExempt($line)) {
            unset($line);

            return;
        }

        $this->resetRuleManagedFields($line, $bankAccount);
        $this->applyFirstMatchingRule($line, $this->ruleRepo->findActiveForAccount($bankAccount), $state);
        $line['status'] = ImportState::deriveLineStatus($line);
        unset($line);
    }

    public function reapplyPreviouslyAppliedRules(ImportState $state, AccountingAccount $bankAccount): int
    {
        $rules = $this->ruleRepo->findActiveForAccount($bankAccount);
        $this->dropRuleWarnings($state);

        $touched = 0;
        foreach ($state->lines as &$line) {
            if (null === ($line['appliedRuleId'] ?? null)) {
                continue;
            }
            if ($this->isRuleExempt($line)) {
                continue;
            }

            $this->resetRuleManagedFields($line, $bankAccount);
            ++$touched;

            foreach ($rules as $rule) {
                if (!$this->ruleMatches($rule, $line)) {
                    continue;
                }

                $this->applicator->apply($rule, $line);
                if ($this->hasRuleWarning($line['ruleWarning'] ?? null)) {
                    $warning = $this->translator->trans('accounting.bank_import.rule.warning.line', [
                        '%line%' => ((int) ($line['idx'] ?? 0)) + 1,
                        '%message%' => $this->formatRuleWarning($line['ruleWarning']),
                    ]);
                    if (!in_array($warning, $state->warnings, true)) {
                        $state->warnings[] = $warning;
                    }
                }
                break;
            }

            $line['status'] = ImportState::deriveLineStatus($line);
        }
        unset($line);

        return $touched;
    }

    /**
     * All conditions must match (AND logic). An empty rule matches everything —
     * useful as a catch-all default at low priority.
     *
     * @param array<string, mixed> $line
     */
    private function ruleMatches(BankImportRule $rule, array $line): bool
    {
        foreach ($rule->getConditions() as $condition) {
            if (!$this->evaluator->matches($condition, $line)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function isProtectedDuplicate(array $line): bool
    {
        return true === ($line['isDuplicate'] ?? false)
            && true !== ($line['forceImportDuplicate'] ?? false);
    }

    /**
     * A line no import rule may fill: a protected duplicate, an ignored line, a line linked to the
     * entries that booked it already, or a line a receipt proposal already drives. A receipt-driven line carries the receipt's accounts and splits, so a
     * rule re-run (after saving a rule, or "reapply rules") must leave it alone - otherwise the rule
     * would overwrite the receipt's values while the proposal stays linked and counted as booked.
     *
     * @param array<string, mixed> $line
     */
    private function isRuleExempt(array $line): bool
    {
        return $this->isProtectedDuplicate($line)
            || true === ($line['isIgnored'] ?? false)
            || [] !== ($line['linkedEntryIds'] ?? [])
            || null !== ($line['appliedProposalId'] ?? null);
    }

    /**
     * @param array<string, mixed> $line
     * @param list<BankImportRule> $rules
     */
    private function applyFirstMatchingRule(array &$line, array $rules, ImportState $state): bool
    {
        foreach ($rules as $rule) {
            if (!$this->ruleMatches($rule, $line)) {
                continue;
            }

            $this->applicator->apply($rule, $line);
            // The rule makes the line ready; while it may be booked already, it stays pending.
            if ([] !== ($line['matchedEntryIds'] ?? [])) {
                $line['status'] = ImportState::deriveLineStatus($line);
            }
            if ($this->hasRuleWarning($line['ruleWarning'] ?? null)) {
                $warning = $this->translator->trans('accounting.bank_import.rule.warning.line', [
                    '%line%' => ((int) ($line['idx'] ?? 0)) + 1,
                    '%message%' => $this->formatRuleWarning($line['ruleWarning']),
                ]);
                if (!in_array($warning, $state->warnings, true)) {
                    $state->warnings[] = $warning;
                }
            }

            return true;
        }

        return false;
    }

    private function hasRuleWarning(mixed $warning): bool
    {
        if (is_array($warning)) {
            return isset($warning['key']) && '' !== (string) $warning['key'];
        }

        return null !== $warning && '' !== (string) $warning;
    }

    private function formatRuleWarning(mixed $warning): string
    {
        if (is_array($warning) && isset($warning['key'])) {
            $params = $warning['params'] ?? [];

            return $this->translator->trans((string) $warning['key'], is_array($params) ? $params : []);
        }

        return (string) $warning;
    }

    private function dropRuleWarnings(ImportState $state): void
    {
        $state->warnings = array_values(array_filter(
            $state->warnings,
            static fn (mixed $warning): bool => !is_string($warning)
                || 1 !== preg_match('/^(Zeile|Line) \d+:/u', $warning),
        ));
    }

    /**
     * @param array<string, mixed> $line
     */
    private function resetRuleManagedFields(array &$line, AccountingAccount $bankAccount): void
    {
        $bankAccountId = (int) $bankAccount->getId();
        $line['appliedRuleId'] = null;
        $line['splits'] = [];
        $line['userTaxRateId'] = null;
        $line['userRemark'] = null;
        $line['userInvoiceNumber'] = null;
        unset($line['ruleWarning']);

        if (((float) ($line['amount'] ?? 0)) >= 0.0) {
            $line['userDebitAccountId'] = $bankAccountId;
            $line['userCreditAccountId'] = null;
        } else {
            $line['userDebitAccountId'] = null;
            $line['userCreditAccountId'] = $bankAccountId;
        }
    }
}
