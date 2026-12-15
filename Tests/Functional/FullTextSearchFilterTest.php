<?php

declare(strict_types=1);

namespace Jul6Art\ApiBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Jul6Art\ApiBundle\Doctrine\DQL\MatchAgainstFunction;
use Jul6Art\ApiBundle\Filter\FullTextSearchFilter;
use Jul6Art\ApiBundle\Tests\Fixtures\Entity\Widget;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The full-text filter: the DQL it writes, the relevance placed first, nothing done for an empty
 * search, a clear refusal without its DQL function — and the SQL that function writes on MariaDB.
 */
#[CoversClass(FullTextSearchFilter::class)]
#[CoversClass(MatchAgainstFunction::class)]
final class FullTextSearchFilterTest extends FilterTestCase
{
    public function testASearchMatchesTheDeclaredColumnsWithTheEscapedQuery(): void
    {
        $queryBuilder = $this->queryBuilder();
        $dql = $this->applyFilter(new FullTextSearchFilter(), $this->parameter('q', 'factur "avis de passage" -(', properties: ['name', 'status']), $queryBuilder);

        self::assertStringContainsString('MATCH_AGAINST(w.name, w.status, :fulltext_p1) > 0', $dql);
        self::assertSame('+"avis de passage" +factur*', $queryBuilder->getParameter('fulltext_p1')?->getValue());
    }

    public function testTheRelevanceComesFirstAndAnOrderAlreadyThereFollows(): void
    {
        $queryBuilder = $this->queryBuilder()->orderBy('w.issuedAt', \SortDirection::Descending);
        $dql = $this->applyFilter(new FullTextSearchFilter(), $this->parameter('q', 'facture', properties: ['name']), $queryBuilder);

        self::assertStringContainsString('MATCH_AGAINST(w.name, :fulltext_p1) AS HIDDEN relevance_p2', $dql);
        self::assertStringEndsWith('ORDER BY relevance_p2 DESC, w.issuedAt DESC', $dql);
    }

    public function testWithoutOrderingTheRelevanceIsNotSelected(): void
    {
        $dql = $this->applyFilter(new FullTextSearchFilter(orderByRelevance: false), $this->parameter('q', 'facture', properties: ['name']));

        self::assertStringNotContainsString('HIDDEN', $dql);
        self::assertStringNotContainsString('ORDER BY', $dql);
    }

    public function testAnEmptyOrOperatorOnlySearchFiltersNothing(): void
    {
        foreach (['', '  ', '- + ( "', 'de la'] as $term) {
            self::assertStringNotContainsString('MATCH_AGAINST', $this->applyFilter(new FullTextSearchFilter(), $this->parameter('q', $term, properties: ['name'])), $term);
        }
    }

    public function testWithoutItsDqlFunctionTheFilterRefusesClearly(): void
    {
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../Fixtures/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $queryBuilder = $entityManager->createQueryBuilder()->select('w')->from(Widget::class, 'w');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('doctrine.orm.dql.string_functions.MATCH_AGAINST');
        $this->applyFilter(new FullTextSearchFilter(), $this->parameter('q', 'facture', properties: ['name']), $queryBuilder);
    }

    public function testTheFunctionWritesBooleanModeSqlOnMariaDb(): void
    {
        $entityManager = $this->entityManagerOn(['driver' => 'pdo_mysql', 'serverVersion' => '11.8.0-MariaDB', 'host' => 'nowhere.invalid']);
        $sql = $entityManager->createQuery(\sprintf('SELECT w FROM %s w WHERE MATCH_AGAINST(w.name, w.status, :q) > 0', Widget::class))->getSQL();

        self::assertIsString($sql);
        self::assertMatchesRegularExpression('/MATCH \(\w+\.name, \w+\.status\) AGAINST \(\? IN BOOLEAN MODE\) > 0/', $sql);
    }

    public function testTheFunctionRefusesAPlatformWithoutFullText(): void
    {
        $entityManager = $this->entityManagerOn(['driver' => 'pdo_sqlite', 'memory' => true]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('MATCH_AGAINST() needs MariaDB or MySQL');
        $entityManager->createQuery(\sprintf('SELECT w FROM %s w WHERE MATCH_AGAINST(w.name, :q) > 0', Widget::class))->getSQL();
    }

    /**
     * An entity manager on the given platform — the MariaDB one never connects: its server version
     * is given, and writing SQL does not need a connection.
     *
     * @param array<string, mixed> $params
     */
    private function entityManagerOn(array $params): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../Fixtures/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->addCustomStringFunction('MATCH_AGAINST', MatchAgainstFunction::class);

        /* @phpstan-ignore argument.type (the parameters of a test connection, not a typed array shape) */
        return new EntityManager(DriverManager::getConnection($params, $config), $config);
    }
}
