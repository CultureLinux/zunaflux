<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\PathExpression;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * MariaDB full-text search in boolean mode:
 * MATCH_AGAINST(a.title, a.summary, :boolean) > 0  =>  MATCH(a.title, a.summary) AGAINST (? IN BOOLEAN MODE) > 0
 *
 * The columns must be the ones of a FULLTEXT index. The boolean expression is built by the caller from
 * letters and digits only: user input never reaches the operators.
 */
final class MatchAgainst extends FunctionNode
{
    /** @var list<PathExpression> */
    private array $columns = [];
    private Node $expression;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        do {
            $this->columns[] = $parser->StateFieldPathExpression();
            $parser->match(TokenType::T_COMMA);
        } while ($parser->getLexer()->isNextToken(TokenType::T_IDENTIFIER));
        $this->expression = $parser->StringPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $columns = array_map(static fn (PathExpression $column): string => $column->dispatch($sqlWalker), $this->columns);

        return sprintf('MATCH(%s) AGAINST (%s IN BOOLEAN MODE)', implode(', ', $columns), $this->expression->dispatch($sqlWalker));
    }
}
