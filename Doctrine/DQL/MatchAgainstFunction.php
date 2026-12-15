<?php

declare(strict_types=1);

namespace Jul6Art\ApiBundle\Doctrine\DQL;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\PathExpression;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * `MATCH_AGAINST(e.title, e.text, :query)` → `MATCH (title, text) AGAINST (? IN BOOLEAN MODE)`.
 *
 * The full-text search of MariaDB and MySQL, in boolean mode, over the columns of one `FULLTEXT`
 * index. Compare it to zero in a WHERE clause (`MATCH_AGAINST(…) > 0`); select it `AS HIDDEN` to
 * order by relevance. The query string is a parameter: build it with
 * {@see \Jul6Art\ApiBundle\Search\FullTextQuery::boolean()}, which escapes what a person types.
 *
 * Registered by the application, like core-bundle's `JSON_TEXT`:
 *
 *   doctrine.orm.dql.string_functions.MATCH_AGAINST: Jul6Art\ApiBundle\Doctrine\DQL\MatchAgainstFunction
 *
 * ⚠️ MariaDB and MySQL only: another platform has no `MATCH … AGAINST`, and the function says so
 * when the SQL is written rather than letting the database answer with a syntax error.
 */
final class MatchAgainstFunction extends FunctionNode
{
    /** @var list<PathExpression> */
    private array $columns = [];

    /** Set by {@see self::parse()}. */
    private Node|string $query;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->columns[] = $parser->StateFieldPathExpression();

        while ($parser->getLexer()->isNextToken(TokenType::T_COMMA)) {
            $parser->match(TokenType::T_COMMA);
            $next = $parser->getLexer()->lookahead?->type;
            if (TokenType::T_INPUT_PARAMETER === $next || TokenType::T_STRING === $next) {
                $this->query = $parser->StringPrimary();
                break;
            }
            $this->columns[] = $parser->StateFieldPathExpression();
        }

        if (!isset($this->query)) {
            throw QueryException::syntaxError('MATCH_AGAINST() expects its columns, then the query as a parameter or a string.');
        }

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $platform = $sqlWalker->getConnection()->getDatabasePlatform();
        if (!$platform instanceof AbstractMySQLPlatform) {
            throw new \LogicException(\sprintf('MATCH_AGAINST() needs MariaDB or MySQL; the connection speaks %s.', $platform::class));
        }

        $columns = array_map(static fn (PathExpression $column): string => $column->dispatch($sqlWalker), $this->columns);
        $query = $this->query instanceof Node ? $this->query->dispatch($sqlWalker) : $sqlWalker->walkStringPrimary($this->query);

        return \sprintf('MATCH (%s) AGAINST (%s IN BOOLEAN MODE)', implode(', ', $columns), $query);
    }
}
