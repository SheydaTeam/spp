<?php
declare(strict_types=1);

namespace Spp\Compiler\Analysis;

use LogicException;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use Spp\Compiler\IR;
use Spp\Compiler\Source\SourceRange;

final class PendingBlock
{
    /** @var list<IR\Operation> */
    public array $operations = [];

    public function __construct(public readonly SourceRange $location, public readonly int $id)
    {
    }

    public function finish(IR\Terminator $terminator): IR\Block
    {
        return new IR\Block($this->location, $this->id, $this->operations, $terminator);
    }
}

final class Transformer
{
    public function lower(CheckedProgram $program): IR\Program
    {
        return new IR\Program(array_map($this->module(...), $program->modules));
    }

    private function module(ModuleInfo $module): IR\Module
    {
        $declarations = [];
        foreach ($module->declarations as $declaration) {
            $declarations[] = $declaration instanceof ClassInfo
                ? $this->classDeclaration($declaration)
                : $this->routine($declaration);
        }
        return new IR\Module(
            $module->file->location($module->namespace),
            $module->namespace->name->toString(),
            $module->imports,
            $declarations,
            $module->file->typingMode,
        );
    }

    private function classDeclaration(ClassInfo $class): IR\ClassDeclaration
    {
        $properties = [];
        foreach ($class->properties as $property) {
            $properties[] = new IR\Property(
                $class->file->location($property->node),
                $property->name,
                $property->type,
                $property->shape,
            );
        }
        return new IR\ClassDeclaration(
            $class->file->location($class->node),
            $class->symbol,
            $properties,
            array_map($this->routine(...), array_values($class->methods)),
        );
    }

    private function routine(RoutineInfo $routine): IR\Routine
    {
        $location = $routine->file->location($routine->node);
        $entry = new PendingBlock($location, 0);
        $blocks = [];
        $next = 1;
        $tail = $this->statements($routine, $routine->node->stmts, $entry, $blocks, $next);
        if (($tail !== null) !== $routine->fallsThrough) {
            throw new LogicException('Checked routine and lowered control flow disagree.');
        }
        if ($tail !== null) {
            $end = $routine->file->source->range($location->endOffset, $location->endOffset);
            $blocks[] = $tail->finish(new IR\ReturnValue($end, null));
        }
        $closures = [];
        foreach ($routine->closures as $closure) {
            $closures[] = $this->routine($closure);
        }
        return new IR\Routine(
            $location,
            $routine->symbol,
            $routine->kind,
            $routine->owner?->symbol,
            $routine->parameters,
            $routine->captures,
            $routine->result,
            array_keys($routine->slots),
            $blocks,
            $closures,
            $routine->file->typingMode,
        );
    }

    /** @param list<Stmt> $statements @param list<IR\Block> $blocks */
    private function statements(
        RoutineInfo $routine,
        array $statements,
        ?PendingBlock $tail,
        array &$blocks,
        int &$next,
    ): ?PendingBlock {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Nop) {
                continue;
            }
            if ($tail === null) {
                throw new LogicException('Unreachable statement passed compatibility analysis.');
            }
            $location = $routine->file->location($statement);
            if ($statement instanceof Stmt\Block) {
                $tail = $this->statements($routine, $statement->stmts, $tail, $blocks, $next);
            } elseif ($statement instanceof Stmt\If_) {
                $tail = $this->conditional($routine, $statement->cond, $statement->stmts, $statement->elseifs,
                    $statement->else, $tail, $blocks, $next, $location);
            } elseif ($statement instanceof Stmt\Return_) {
                $value = $statement->expr === null ? null : $this->expression($routine, $statement->expr);
                $blocks[] = $tail->finish(new IR\ReturnValue($location, $value));
                $tail = null;
            } elseif ($statement instanceof Stmt\Expression) {
                $expr = $statement->expr;
                if ($expr instanceof Expr\Assign) {
                    $value = $this->expression($routine, $expr->expr);
                    $tail->operations[] = $expr->var instanceof Expr\Variable
                        ? new IR\StoreLocal($location, $routine->slots[$expr->var->name], $value)
                        : new IR\StoreProperty($location, $this->expression($routine, $expr->var), $value);
                } elseif ($expr instanceof Expr\Throw_) {
                    $blocks[] = $tail->finish(new IR\ThrowInvalidArgument(
                        $location,
                        $this->expression($routine, $expr->expr->args[0]->value),
                    ));
                    $tail = null;
                } else {
                    $tail->operations[] = new IR\Discard($location, $this->expression($routine, $expr));
                }
            } else {
                throw new LogicException('No transformer for checked statement.');
            }
        }
        return $tail;
    }

    /**
     * Lower an if/elseif/else chain into one branch per condition and one join.
     *
     * @param list<Stmt\ElseIf_> $elseifs
     */
    private function conditional(
        RoutineInfo $routine,
        Expr $condition,
        array $stmts,
        array $elseifs,
        ?Stmt\Else_ $else,
        PendingBlock $tail,
        array &$blocks,
        int &$next,
        SourceRange $location,
    ): ?PendingBlock {
        $yesId = $next++;
        $noId = $next++;
        $join = $next++;
        $blocks[] = $tail->finish(new IR\Branch($location, $this->expression($routine, $condition), $yesId, $noId));
        $yes = $this->statements($routine, $stmts, new PendingBlock($location, $yesId), $blocks, $next);
        if ($yes !== null) {
            $blocks[] = $yes->finish(new IR\Jump($location, $join));
        }
        if ($elseifs !== []) {
            $elseif = array_shift($elseifs);
            $elseifLocation = $routine->file->location($elseif);
            $no = $this->conditional($routine, $elseif->cond, $elseif->stmts, $elseifs, $else,
                new PendingBlock($elseifLocation, $noId), $blocks, $next, $elseifLocation);
        } else {
            $elseLocation = $else === null ? $location : $routine->file->location($else);
            $no = $this->statements($routine, $else?->stmts ?? [], new PendingBlock($elseLocation, $noId),
                $blocks, $next);
        }
        if ($no !== null) {
            $blocks[] = $no->finish(new IR\Jump($location, $join));
        }
        return $yes === null && $no === null ? null : new PendingBlock($location, $join);
    }

    private function expression(RoutineInfo $routine, Expr $expr): IR\Expression
    {
        $loc = $routine->file->location($expr);
        $info = $routine->expressions[$expr];
        $type = $info->value->type;
        return match (true) {
            $expr instanceof Scalar\Int_, $expr instanceof Scalar\String_ => new IR\Literal($loc, $expr->value),
            $expr instanceof Expr\ConstFetch => new IR\Literal($loc, match (strtolower($expr->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
            }),
            $expr instanceof Expr\ClassConstFetch => new IR\Literal($loc, $info->constant),
            $expr instanceof Expr\UnaryMinus => new IR\Literal($loc, -$expr->expr->value),
            $expr instanceof Expr\BooleanNot => new IR\BooleanNot($loc, $this->expression($routine, $expr->expr)),
            $expr instanceof Expr\Ternary => new IR\ConditionalValue($loc, $type,
                $this->expression($routine, $expr->cond),
                $expr->if === null ? null : $this->expression($routine, $expr->if),
                $this->expression($routine, $expr->else)),
            $expr instanceof Expr\Variable => new IR\LocalRead($loc, $type, $info->index),
            $expr instanceof Expr\BinaryOp => $this->binary($routine, $expr, $loc),
            $expr instanceof Expr\Array_ && $type === IR\ValueType::MethodCallback => new IR\MethodCallback(
                $loc,
                $this->expression($routine, $expr->items[0]->value),
                $info->target,
            ),
            $expr instanceof Expr\Array_ => new IR\ListValue($loc, array_map(
                fn ($item): IR\Expression => $this->expression($routine, $item->value),
                $expr->items,
            )),
            $expr instanceof Expr\ArrayDimFetch => new IR\ListRead(
                $loc,
                $type,
                $this->expression($routine, $expr->var),
                $this->expression($routine, $expr->dim),
                $info->index,
            ),
            $expr instanceof Expr\PropertyFetch => new IR\PropertyRead(
                $loc,
                $type,
                $this->expression($routine, $expr->var),
                $info->target,
                $expr->name->toString(),
            ),
            $expr instanceof Expr\FuncCall && $info->target instanceof IR\NativeCapability => new IR\NativeCall(
                $loc, $info->target, $this->arguments($routine, $expr),
            ),
            $expr instanceof Expr\FuncCall => new IR\FunctionCall(
                $loc, $type, $info->target, $this->arguments($routine, $expr),
            ),
            $expr instanceof Expr\MethodCall => new IR\MethodCall(
                $loc, $type, $this->expression($routine, $expr->var), $info->target, $this->arguments($routine, $expr),
            ),
            $expr instanceof Expr\New_ => new IR\ObjectCreate($loc, $info->target, $this->arguments($routine, $expr)),
            $expr instanceof Expr\Closure => new IR\ClosureCreate($loc, $info->target, array_map(
                fn (ClosureUse $use): IR\Expression => $this->expression($routine, $use->var),
                $expr->uses,
            )),
            default => throw new LogicException('No transformer for checked expression.'),
        };
    }

    private function binary(RoutineInfo $routine, Expr\BinaryOp $expr, SourceRange $location): IR\Binary|IR\ShortCircuit
    {
        $left = $this->expression($routine, $expr->left);
        $right = $this->expression($routine, $expr->right);
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\LogicalAnd) {
            return new IR\ShortCircuit($location, $left, $right, evaluateRightWhen: true);
        }
        if ($expr instanceof Expr\BinaryOp\BooleanOr || $expr instanceof Expr\BinaryOp\LogicalOr) {
            return new IR\ShortCircuit($location, $left, $right, evaluateRightWhen: false);
        }
        $notIdentical = $expr instanceof Expr\BinaryOp\NotIdentical;
        $comparison = new IR\Binary(
            $location,
            $notIdentical ? IR\Operator::Identical : IR\Operator::from($expr->getOperatorSigil()),
            $left,
            $right,
        );
        return $notIdentical ? $this->negate($comparison, $location) : $comparison;
    }

    private function negate(IR\Expression $operand, SourceRange $location): IR\Binary
    {
        return new IR\Binary($location, IR\Operator::Identical, $operand, new IR\Literal($location, false));
    }

    /** @return list<IR\Expression> */
    private function arguments(RoutineInfo $routine, Expr\FuncCall|Expr\MethodCall|Expr\New_ $expr): array
    {
        return array_map(fn ($arg): IR\Expression => $this->expression($routine, $arg->value), $expr->args);
    }
}
