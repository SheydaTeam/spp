<?php
declare(strict_types=1);

namespace Spp\Compiler\Source;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;

/**
 * Recognizes the conventional `if (!defined('ABSPATH')) exit;` access guard.
 *
 * The guard is native access wiring, not protected product logic. Whole-file
 * sources may place it at file scope or directly inside a namespace block. The
 * generated bootstrap keeps the equivalent native check, so the guard never
 * enters typed IR or bytecode.
 */
final class AbspathGuard
{
    /** @param list<Node\Stmt> $statements */
    public static function found(array $statements): bool
    {
        foreach ($statements as $statement) {
            if (self::matches($statement)) {
                return true;
            }
            if ($statement instanceof Stmt\Namespace_) {
                foreach ($statement->stmts as $child) {
                    if (self::matches($child)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public static function contains(string $source): bool
    {
        try {
            $ast = (new ParserFactory())
                ->createForVersion(PhpVersion::fromString(ParserAdapter::SOURCE_VERSION))
                ->parse($source);
        } catch (\Throwable) {
            return false;
        }
        return $ast !== null && self::found($ast);
    }

    public static function matches(Node $node): bool
    {
        if (!$node instanceof Stmt\If_ || $node->elseifs !== [] || $node->else !== null) {
            return false;
        }
        $condition = $node->cond;
        if (!$condition instanceof Expr\BooleanNot || !$condition->expr instanceof Expr\FuncCall) {
            return false;
        }
        $call = $condition->expr;
        if (!$call->name instanceof Node\Name || strtolower($call->name->toString()) !== 'defined'
            || $call->isFirstClassCallable() || count($call->args) !== 1) {
            return false;
        }
        $argument = $call->args[0];
        if (!$argument instanceof Node\Arg || $argument->name !== null || $argument->unpack || $argument->byRef
            || !$argument->value instanceof Scalar\String_ || $argument->value->value !== 'ABSPATH') {
            return false;
        }
        $statements = $node->stmts ?? [];
        if (count($statements) !== 1 || !$statements[0] instanceof Stmt\Expression) {
            return false;
        }
        $exit = $statements[0]->expr;
        return $exit instanceof Expr\Exit_ && $exit->expr === null;
    }
}
