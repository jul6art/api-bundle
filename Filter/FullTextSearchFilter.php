<?php

declare(strict_types=1);

namespace Jul6Art\ApiBundle\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\JsonSchemaFilterInterface;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use Doctrine\ORM\Query\Expr\OrderBy;
use Doctrine\ORM\QueryBuilder;
use Jul6Art\ApiBundle\Doctrine\DQL\MatchAgainstFunction;
use Jul6Art\ApiBundle\Search\FullTextQuery;

/**
 * `?q=…` → the rows whose `FULLTEXT` index matches, the most relevant first (MariaDB, MySQL).
 *
 * Declared on the resource, with the columns of ONE full-text index, in its order:
 *
 *   #[QueryParameter(key: 'q', filter: new FullTextSearchFilter(), properties: ['title', 'text'])]
 *
 * What is typed goes through {@see FullTextQuery::boolean()}: each word a required prefix, a quoted
 * phrase kept, every operator escaped. The relevance is selected `AS HIDDEN` and placed FIRST in the
 * ORDER BY — the ordering filters of the request (a clicked column) follow it, as tie-breakers.
 *
 * ⚠️ It needs the DQL function `MATCH_AGAINST` registered (see {@see MatchAgainstFunction}); without
 * it, the filter refuses at once, naming the line to add, rather than failing deep in the parser.
 */
final readonly class FullTextSearchFilter implements FilterInterface, OpenApiParameterFilterInterface, JsonSchemaFilterInterface
{
    use ParameterFilterTrait;

    public const string FUNCTION = 'MATCH_AGAINST';

    public function __construct(private bool $orderByRelevance = true, private int $minLength = 3)
    {
    }

    /**
     * @param class-string         $resourceClass
     * @param array<string, mixed> $context
     */
    public function apply(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        $parameter = $this->parameterOf($context);
        $value = $parameter instanceof Parameter ? $this->valueOf($parameter) : null;
        $alias = $this->rootAliasOf($queryBuilder);
        $properties = $parameter?->getProperties() ?? [];

        if (null === $alias || !\is_string($value) || [] === $properties) {
            return;
        }

        $query = FullTextQuery::boolean($value, $this->minLength);
        if (null === $query) {
            return;
        }

        if (null === $queryBuilder->getEntityManager()->getConfiguration()->getCustomStringFunction(self::FUNCTION)) {
            throw new \LogicException(\sprintf('FullTextSearchFilter needs the DQL function %s: add "doctrine.orm.dql.string_functions.%1$s: %s" to config/packages/doctrine.yaml.', self::FUNCTION, MatchAgainstFunction::class));
        }

        $columns = [];
        foreach ($properties as $property) {
            if (\is_string($property) && '' !== $property) {
                $columns[] = $alias.'.'.$property;
            }
        }
        $columns = implode(', ', $columns);
        $name = $queryNameGenerator->generateParameterName('fulltext');
        $match = \sprintf('%s(%s, :%s)', self::FUNCTION, $columns, $name);

        $queryBuilder->andWhere($match.' > 0')->setParameter($name, $query);

        if ($this->orderByRelevance) {
            $relevance = $queryNameGenerator->generateParameterName('relevance');
            $queryBuilder->addSelect(\sprintf('%s AS HIDDEN %s', $match, $relevance));

            // First in the ORDER BY: the orders already there (a filter declared before this one)
            // and those added after it become tie-breakers.
            /** @var list<OrderBy> $orders */
            $orders = $queryBuilder->getDQLPart('orderBy');
            $queryBuilder->resetDQLPart('orderBy')->orderBy($relevance, \SortDirection::Descending);
            foreach ($orders as $order) {
                $queryBuilder->addOrderBy($order);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getSchema(Parameter $parameter): array
    {
        return ['type' => 'string'];
    }
}
