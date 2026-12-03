<?php
declare(strict_types=1);

namespace Spp\Compiler\Source;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PhpParser\Token;
use Spp\Compiler\CompilationException;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;

final readonly class ParsedSource
{
    /** @param list<Stmt> $statements @param list<Token> $tokens */
    public function __construct(public SourceFile $source, public array $statements, public array $tokens)
    {
    }

    public function location(Node $node): SourceRange
    {
        $startLine = max(1, $node->getStartLine());
        return $this->source->range(
            $node->getStartFilePos(),
            $node->getEndFilePos() + 1,
            $startLine,
            max($startLine, $node->getEndLine()),
        );
    }
}

final class ParserAdapter
{
    public const SOURCE_VERSION = '8.0';

    public function parse(SourceFile $source): ParsedSource
    {
        if (strlen($source->contents) > SourceLoader::MAX_FILE_BYTES) {
            throw SourceLoader::fail(DiagnosticCode::Limit, 'The source exceeds the compiler byte budget.', $source->path);
        }
        $parser = (new ParserFactory())->createForVersion(PhpVersion::fromString(self::SOURCE_VERSION));
        $errors = new Collecting();
        $statements = $parser->parse($source->contents, $errors);
        if ($errors->hasErrors()) {
            throw new CompilationException($this->diagnostics($source, $errors, DiagnosticCode::Syntax, 'source'));
        }
        return new ParsedSource($source, $statements ?? [], $parser->getTokens());
    }

    public function normalize(ParsedSource $parsed): ParsedSource
    {
        $errors = new Collecting();
        $traverser = new NodeTraverser(new NameResolver($errors, ['replaceNodes' => false]));
        $statements = $traverser->traverse($parsed->statements);
        if ($errors->hasErrors()) {
            throw new CompilationException($this->diagnostics(
                $parsed->source,
                $errors,
                DiagnosticCode::Declaration,
                'namespace',
            ));
        }
        return new ParsedSource($parsed->source, $statements, $parsed->tokens);
    }

    /** @return non-empty-list<Diagnostic> */
    private function diagnostics(SourceFile $source, Collecting $errors, DiagnosticCode $code, string $feature): array
    {
        return array_map(static function (Error $error) use ($source, $code, $feature): Diagnostic {
            $attributes = $error->getAttributes();
            $end = $attributes['endFilePos'] ?? null;
            $line = max(1, $error->getStartLine());
            return new Diagnostic(
                $code,
                $error->getRawMessage(),
                $source->range(
                    $attributes['startFilePos'] ?? null,
                    $end === null ? null : $end + 1,
                    $line,
                    max($line, $error->getEndLine()),
                ),
                $feature,
                'PHP-Parser rejected the source during parsing or lexical name resolution.',
            );
        }, array_slice($errors->getErrors(), 0, 50));
    }
}
