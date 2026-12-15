<?php

declare(strict_types=1);

namespace Jul6Art\ApiBundle\Search;

/**
 * What a person types in a search box, turned into a careful boolean full-text query.
 *
 * - each word becomes a required prefix, `+word*`: `factur` finds « facture » and « factures »;
 * - a phrase between double quotes stays a phrase, `+"exact words"`, EVERY word kept: InnoDB matches a phrase on
 *   its words in order, short words and stopwords included — `"avis passage"` does not find « avis de passage »;
 *   a phrase of nothing but such words is dropped (it would match nothing);
 * - every operator typed (`+ - < > ( ) ~ * " @`) is removed rather than obeyed: a stray `-` must not
 *   exclude, a lone `(` must not break the query;
 * - a word shorter than the index's minimum token size (InnoDB: 3) or in InnoDB's default stopword
 *   list is dropped: required, it would match nothing, since the index never stored it.
 *
 * Accents are left as typed: the column's collation (`utf8mb4_unicode_ci`) already folds them, so
 * `électricité` finds « electricite ».
 */
final class FullTextQuery
{
    /** InnoDB's default full-text stopwords (`INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD`). */
    public const array STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

    /** A bound on what one search box sends to the database. */
    public const int MAX_TERMS = 12;

    /**
     * @return string|null `null` when nothing searchable remains — the caller filters nothing
     */
    public static function boolean(string $input, int $minLength = 3): ?string
    {
        $terms = [];

        preg_match_all('/"([^"]*)"/u', $input, $phrases);
        foreach ($phrases[1] as $phrase) {
            $words = self::split($phrase);
            if ([] !== self::searchable($words, $minLength)) {
                $terms[] = '+"'.implode(' ', $words).'"';
            }
        }

        $rest = (string) preg_replace('/"[^"]*"/u', ' ', $input);
        foreach (self::searchable(self::split($rest), $minLength) as $word) {
            $terms[] = '+'.$word.'*';
        }

        $terms = \array_slice(array_values(array_unique($terms)), 0, self::MAX_TERMS);

        return [] === $terms ? null : implode(' ', $terms);
    }

    /**
     * The words of a text: letters and digits, every operator and punctuation a separator.
     *
     * @return list<string>
     */
    private static function split(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The words the index stored: long enough, and not a stopword.
     *
     * @param list<string> $words
     *
     * @return list<string>
     */
    private static function searchable(array $words, int $minLength): array
    {
        return array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) >= $minLength && !\in_array(mb_strtolower($word), self::STOPWORDS, true)));
    }
}
