<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The `data-zt-for` clause (§5.2 Loops):
 *   for_clause = identifier "in" pipe_expr { for_param }
 *   for_param  = "limit" ":" no_pipe_expr | "offset" ":" no_pipe_expr | "reversed"
 * The collection and the limit/offset expressions are compiled in the
 * enclosing scope (the loop variable is not visible to them). Parsing reuses
 * the expression lexer and grammar (§5.4).
 */
final class ForClause
{
    /**
     * @param list<string> $chars decoded code points of the directive value
     * @param list<int> $offs original byte offset of each code point
     * @param array $decls enclosing declaration groups
     * @return array{var: ?string, varOff: int, inOff: int, inSeen: bool,
     *     collection: ?array, collOff: int, params: list<array>, reversed: bool,
     *     errors: list<array>}
     */
    public static function parse(array $chars, array $offs, int $exprEnd, array $decls, int $decodeErrorOff = -1, array $appKeys = [], array $hostFilters = []): array
    {
        return (new Expr($chars, $offs, $exprEnd, $decls, $decodeErrorOff, $appKeys, $hostFilters))->parseForClause();
    }
}