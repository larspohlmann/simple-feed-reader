<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\Query\AST\ArithmeticExpression;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * LATEST_INSTANT(a, b, …): the newest non-null instant, null when every one is null. Each argument may be a
 * parenthesised subselect. GREATEST (MySQL) and multi-argument MAX (SQLite) are null as soon as one argument is, so
 * each argument is floored with a date older than any stored one and the floor is nulled again.
 */
final class LatestInstantFunction extends FunctionNode
{
    public const string NAME = 'LATEST_INSTANT';
    private const string FLOOR = '1000-01-01 00:00:00';

    /** @var list<ArithmeticExpression> */
    private array $instants = [];

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->instants = [$parser->ArithmeticExpression()];
        do {
            $parser->match(TokenType::T_COMMA);
            $this->instants[] = $parser->ArithmeticExpression();
        } while ($parser->getLexer()->isNextToken(TokenType::T_COMMA));
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $floored = array_map(
            static fn (ArithmeticExpression $instant): string => \sprintf(
                "COALESCE(%s, '%s')",
                $sqlWalker->walkArithmeticExpression($instant),
                self::FLOOR,
            ),
            $this->instants,
        );

        return \sprintf(
            "NULLIF(%s(%s), '%s')",
            $sqlWalker->getConnection()->getDatabasePlatform() instanceof SQLitePlatform ? 'MAX' : 'GREATEST',
            implode(', ', $floored),
            self::FLOOR,
        );
    }
}
