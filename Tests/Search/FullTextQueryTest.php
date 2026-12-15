<?php

declare(strict_types=1);

namespace Jul6Art\ApiBundle\Tests\Search;

use Jul6Art\ApiBundle\Search\FullTextQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a person types becomes a careful boolean query: required prefixes, phrases kept, operators
 * escaped, words the index never stored dropped.
 */
#[CoversClass(FullTextQuery::class)]
final class FullTextQueryTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function inputs(): iterable
    {
        yield 'a word becomes a required prefix' => ['factur', '+factur*'];
        yield 'every word is required' => ['facture eau', '+facture* +eau*'];
        yield 'accents stay as typed (the collation folds them)' => ['électricité', '+électricité*'];
        yield 'a quoted phrase stays a phrase, its short words kept' => ['"avis de passage" eau', '+"avis de passage" +eau*'];
        yield 'a phrase of stopwords alone is dropped' => ['"de la" eau', '+eau*'];
        yield 'operators inside a phrase are removed' => ['"avis (de) -passage*"', '+"avis de passage"'];
        yield 'a typed operator is removed, not obeyed' => ['-facture +eau* (gaz) ~élec <a> @x', '+facture* +eau* +gaz* +élec*'];
        yield 'a lone quote or parenthesis does not break' => ['facture "eau (', '+facture* +eau*'];
        yield 'short words and stopwords are dropped' => ['la facture of the eau', '+facture* +eau*'];
        yield 'digits are words' => ['F-2026-0042', '+2026* +0042*'];
        yield 'a repeated word counts once' => ['eau eau EAU', '+eau* +EAU*'];
        yield 'nothing searchable left' => ['- + " ( ) * de la', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('inputs')]
    public function testTheInputBecomesACarefulBooleanQuery(string $input, ?string $expected): void
    {
        self::assertSame($expected, FullTextQuery::boolean($input));
    }

    public function testTheQueryIsBounded(): void
    {
        $many = implode(' ', array_map(static fn (int $i): string => 'mot'.$i, range(1, 40)));

        self::assertCount(FullTextQuery::MAX_TERMS, explode(' ', (string) FullTextQuery::boolean($many)));
    }

    public function testNoOperatorSurvivesInsideATerm(): void
    {
        foreach (['+', '-', '<', '>', '(', ')', '~', '@'] as $operator) {
            $query = (string) FullTextQuery::boolean('facture'.$operator.'eau');
            self::assertSame('+facture* +eau*', $query, $operator);
        }
    }
}
