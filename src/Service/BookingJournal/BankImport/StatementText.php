<?php

declare(strict_types=1);

namespace App\Service\BookingJournal\BankImport;

/**
 * Whether the text of a statement line (counterparty, purpose, references) names something known
 * from elsewhere: a document number, a supplier, the remark of a journal entry. Shared by the
 * matchers that look for the counterpart of a statement line.
 *
 * Banks add, drop and move separators at will, so everything is compared in lower case without
 * punctuation.
 */
final class StatementText
{
    /** Legal forms do not identify anyone and must not drive a match. */
    private const STOPWORDS = ['gmbh', 'mbh', 'gbr', 'ohg', 'kgaa', 'ltd', 'inc', 'plc'];

    /** Shorter numbers and words turn up in unrelated texts by chance. */
    private const MIN_LENGTH = 4;

    /**
     * Whether the document number appears in the purpose or the references as a whole number, not as
     * a fragment of a longer one: RE-2026-5 is not named by RE-2026-50.
     *
     * @param array<string, mixed> $line
     */
    public static function mentionsNumber(array $line, ?string $number): bool
    {
        $needle = self::alnum((string) $number);
        if (\strlen($needle) < self::MIN_LENGTH) {
            return false;
        }

        return self::containsWholeNumber(self::alnum(
            ((string) ($line['purpose'] ?? '')).' '
            .((string) ($line['endToEndId'] ?? '')).' '
            .((string) ($line['mandateReference'] ?? ''))
        ), $needle);
    }

    /**
     * Whether the counterparty or the purpose names all significant words of the given name. One
     * shared word is too weak (two firms can share a first name), and a word counts only as a whole:
     * "Metro" does not name "Metropol Gebäudereinigung". A name without a significant word (only
     * short words or legal forms) is never found.
     *
     * @param array<string, mixed> $line
     */
    public static function mentionsName(array $line, string $name): bool
    {
        $words = self::significantWords($name);

        return [] !== $words && \count(self::wordsFound($line, $words)) === \count($words);
    }

    /**
     * Whether the counterparty or the purpose shares at least one significant word with a text. Good
     * enough to prefer one candidate over another, not to decide on its own.
     *
     * @param array<string, mixed> $line
     */
    public static function sharesWordWith(array $line, string $text): bool
    {
        return [] !== self::wordsFound($line, self::significantWords($text));
    }

    /**
     * @param array<string, mixed> $line
     * @param list<string>         $words
     *
     * @return list<string>
     */
    private static function wordsFound(array $line, array $words): array
    {
        // words() collapses every separator to a single space; padding both ends lets a plain space
        // delimit words, so " token " matches a whole word only, never a longer word it is part of.
        $haystack = ' '.self::words((string) ($line['counterpartyName'] ?? '')).' '.self::words((string) ($line['purpose'] ?? '')).' ';

        return array_values(array_filter($words, static fn (string $word): bool => str_contains($haystack, ' '.$word.' ')));
    }

    /**
     * @return list<string> lower-case words of at least four characters, legal forms dropped
     */
    private static function significantWords(string $text): array
    {
        return array_values(array_filter(
            explode(' ', self::words($text)),
            static fn (string $word): bool => \strlen($word) >= self::MIN_LENGTH && !\in_array($word, self::STOPWORDS, true),
        ));
    }

    /** Lower-cases and collapses punctuation to single spaces for whole-word matching. */
    private static function words(string $value): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)));
    }

    /** Lower-cases and reduces to letters and digits, so references survive the bank's spacing. */
    private static function alnum(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value));
    }

    /**
     * Both sides have lost their separators, so "re20265" (RE-2026-5) is a plain substring of
     * "re202650" (RE-2026-50); an occurrence flanked by a digit on either side is therefore part of a
     * different, longer number and does not count. Adjacent letters are allowed, so a number running
     * straight into surrounding words still matches.
     */
    private static function containsWholeNumber(string $references, string $needle): bool
    {
        $length = \strlen($needle);
        $offset = 0;
        while (false !== ($pos = strpos($references, $needle, $offset))) {
            $before = $pos > 0 ? $references[$pos - 1] : '';
            $after = $references[$pos + $length] ?? '';
            if (!self::isAsciiDigit($before) && !self::isAsciiDigit($after)) {
                return true;
            }
            $offset = $pos + 1;
        }

        return false;
    }

    /** True only for a single ASCII digit byte; safe on the multibyte bytes alnum() may leave. */
    private static function isAsciiDigit(string $char): bool
    {
        return '' !== $char && $char >= '0' && $char <= '9';
    }
}
