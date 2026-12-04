<?php
declare(strict_types=1);

namespace Spp\Compiler\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\Source\ParsedSource;
use Spp\Compiler\Source\AbspathGuard;

final class SyntaxAnalyzer
{
    private const MAX_NODES = 50_000;
    private const MAX_DEPTH = 128;
    private const MAX_DIAGNOSTICS = 50;

    public function __construct(private readonly FeatureRegistry $registry)
    {
    }

    /** @return list<Diagnostic> */
    public function inspect(ParsedSource $file): array
    {
        $errors = [];
        $count = 0;
        $header = $file->statements[0] ?? null;
        $first = $file->tokens[0] ?? null;
        if ($first?->id !== T_OPEN_TAG || strncasecmp($first->text, '<?php', 5) !== 0) {
            $errors[] = $this->issue($file, $header, 'source', 'Start the source with <?php.', DiagnosticCode::Declaration);
        }
        if ($header instanceof Stmt\Declare_) {
            $option = $header->declares[0] ?? null;
            if ($header->stmts !== null || count($header->declares) !== 1 || $option === null
                || strtolower($option->key->toString()) !== 'strict_types'
                || !$option->value instanceof Scalar\Int_ || !in_array($option->value->value, [0, 1], true)) {
                $errors[] = $this->issue($file, $header, 'source',
                    'The only supported file directive is a leading declare(strict_types=0) or declare(strict_types=1).',
                    DiagnosticCode::Declaration);
            }
        }

        $namespaces = 0;
        foreach ($file->statements as $index => $node) {
            if ($node instanceof Stmt\Namespace_) {
                ++$namespaces;
                if ($node->name === null || $namespaces > 1) {
                    $errors[] = $this->issue($file, $node, 'namespace', 'Compile one named namespace per file.', DiagnosticCode::Declaration, 'Split additional namespace blocks into separate source files.');
                }
            } elseif (($index !== 0 || !$node instanceof Stmt\Declare_) && !AbspathGuard::matches($node)) {
                $errors[] = $this->issue($file, $node, 'source', 'Only a named namespace and an optional leading strict-types declaration are allowed at file scope.');
            }
            $this->visit($file, $node, null, 1, $count, $errors);
            if (count($errors) >= self::MAX_DIAGNOSTICS || $count > self::MAX_NODES) {
                break;
            }
        }
        if ($namespaces === 0) {
            $errors[] = $this->issue($file, null, 'namespace', 'Declare a named namespace.', DiagnosticCode::Declaration);
        }
        return array_slice($errors, 0, self::MAX_DIAGNOSTICS);
    }

    /** @param list<Diagnostic> $errors */
    private function visit(ParsedSource $file, Node $node, ?Node $parent, int $depth, int &$count, array &$errors): void
    {
        if (count($errors) >= self::MAX_DIAGNOSTICS || $count > self::MAX_NODES) {
            return;
        }
        if (($parent === null || $parent instanceof Stmt\Namespace_) && AbspathGuard::matches($node)) {
            // Native access wiring: the generated bootstrap keeps this check.
            return;
        }
        if (++$count > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            $errors[] = $this->issue($file, $node, 'source', 'Reduce the size or nesting of this source.', DiagnosticCode::Limit);
            return;
        }
        $feature = $this->registry->forAst($node->getType());
        $error = !$feature->accepted()
            ? $this->issue($file, $node, $feature->id, 'Unsupported PHP construct: ' . $node->getType() . '.')
            : $this->checkShape($file, $node, $parent);
        if ($error !== null) {
            $errors[] = $error;
        }
        foreach ($node->getSubNodeNames() as $name) {
            $value = $node->$name;
            if ($value instanceof Node) {
                $this->visit($file, $value, $node, $depth + 1, $count, $errors);
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    if ($item instanceof Node) {
                        $this->visit($file, $item, $node, $depth + 1, $count, $errors);
                    }
                }
            }
        }
    }

    private function checkShape(ParsedSource $file, Node $node, ?Node $parent): ?Diagnostic
    {
        if ($node instanceof Expr\Ternary && $node->cond instanceof Expr\Ternary
            && $node->getStartTokenPos() === $node->cond->getStartTokenPos()
            && ($node->if !== null || $node->cond->if !== null)) {
            return $this->issue($file, $node, 'operator', 'Parenthesize a nested ternary used as a condition.');
        }
        $feature = match (true) {
            $parent instanceof Stmt\Namespace_
                && !$node instanceof Stmt\Function_ && !$node instanceof Stmt\Class_ && !$node instanceof Stmt\Use_
                && !$node instanceof Node\Name && !$node instanceof Stmt\Nop => 'source',
            ($node instanceof Stmt\Function_ || $node instanceof Stmt\Use_) && !$parent instanceof Stmt\Namespace_ => 'source',
            $node instanceof Stmt\Namespace_ && $parent !== null => 'namespace',
            $node instanceof Stmt\Declare_ && $parent !== null => 'source',
            $node instanceof Stmt\Use_ && !in_array($node->type, [Stmt\Use_::TYPE_NORMAL, Stmt\Use_::TYPE_FUNCTION], true) => 'namespace',
            $node instanceof Stmt\Class_ && $node->name === null => 'anonymous-class',
            $node instanceof Stmt\Class_ && ($node->extends !== null || $node->implements !== []) => 'inheritance',
            $node instanceof Stmt\Class_ && (($node->flags & ~\PhpParser\Modifiers::FINAL) !== 0
                || !$parent instanceof Stmt\Namespace_) => 'class',
            $parent instanceof Stmt\Class_ && !$node instanceof Node\Identifier && !$node instanceof Node\Name
                && !$node instanceof Stmt\Nop && !$node instanceof Stmt\Property && !$node instanceof Stmt\ClassMethod
                && !$node instanceof Stmt\ClassConst => 'class',
            $node instanceof Stmt\ClassConst && (!$parent instanceof Stmt\Class_
                || ($node->flags & ~\PhpParser\Modifiers::PUBLIC) !== 0 || $node->type !== null) => 'class-constant',
            $node instanceof Expr\ClassConstFetch
                && (!$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) => 'class-constant',
            $node instanceof Stmt\ClassMethod && $node->isStatic() => 'static-member',
            $node instanceof Stmt\ClassMethod && (!$node->isPublic() || $node->stmts === null
                || ($node->flags & ~\PhpParser\Modifiers::PUBLIC) !== 0) => 'method',
            $node instanceof Stmt\Property && $node->isStatic() => 'static-member',
            $node instanceof Stmt\Property && ($node->flags !== \PhpParser\Modifiers::PRIVATE || $node->hooks !== []) => 'property',
            $node instanceof Node\PropertyItem && $node->default !== null => 'property',
            ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod || $node instanceof Expr\Closure
                || $node instanceof Node\ClosureUse || $node instanceof Node\Param || $node instanceof Node\ArrayItem
                || $node instanceof Node\Arg) && $node->byRef => 'reference',
            $node instanceof Node\Param && ($node->default !== null || $node->variadic || $node->flags !== 0 || $node->hooks !== []) => 'type',
            $node instanceof Node\Arg && ($node->name !== null || $node->unpack) => 'function',
            $node instanceof Expr\Closure && (!$node->static || $node->uses === []) => 'closure',
            $node instanceof Expr\Variable && !is_string($node->name) => 'dynamic-variable',
            $node instanceof Expr\Assign && (!$parent instanceof Stmt\Expression
                || !($node->var instanceof Expr\Variable || $node->var instanceof Expr\PropertyFetch)) => 'local',
            $node instanceof Expr\Throw_ && !$parent instanceof Stmt\Expression => 'exception',
            ($node instanceof Expr\FuncCall && !$node->name instanceof Node\Name)
                || ($node instanceof Expr\MethodCall && !$node->name instanceof Node\Identifier) => 'dynamic-call',
            $node instanceof Expr\PropertyFetch && (!$node->name instanceof Node\Identifier
                || !$node->var instanceof Expr\Variable) => 'dynamic-property',
            $node instanceof Expr\MethodCall && !$node->var instanceof Expr\Variable => 'method',
            $node instanceof Expr\New_ && !$node->class instanceof Node\Name => 'class',
            $node instanceof Expr\New_ && in_array(strtolower($node->class->toString()), ['self', 'static', 'parent'], true) => 'inheritance',
            $node instanceof Node\ArrayItem && ($node->key !== null || $node->unpack) => 'list',
            $node instanceof Expr\Array_ && in_array(null, $node->items, true) => 'list',
            $node instanceof Expr\ArrayDimFetch && $node->dim === null => 'list',
            $node instanceof Expr\UnaryMinus && !$node->expr instanceof Scalar\Int_ => 'literal.scalar',
            $node instanceof Scalar\Int_ && strncasecmp((string) $node->getAttribute('rawValue'), '0o', 2) === 0 => 'literal.scalar',
            default => null,
        };
        return $feature === null ? null : $this->issue(
            $file,
            $node,
            $feature,
            'Unsupported form of ' . $node->getType() . '.',
        );
    }

    private function issue(
        ParsedSource $file,
        ?Node $node,
        string $feature,
        string $message,
        DiagnosticCode $code = DiagnosticCode::UnsupportedSyntax,
        ?string $suggestion = null,
    ): Diagnostic {
        return new Diagnostic(
            $code,
            $message,
            $node === null ? $file->source->range(0, 0) : $file->location($node),
            $feature,
            $this->registry->get($feature)->constraints,
            $suggestion,
        );
    }
}
