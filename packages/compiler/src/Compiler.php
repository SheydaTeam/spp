<?php
declare(strict_types=1);

namespace Spp\Compiler;

use Spp\Compiler\Analysis\Analyzer;
use Spp\Compiler\Analysis\FeatureRegistry;
use Spp\Compiler\Analysis\SyntaxAnalyzer;
use Spp\Compiler\Analysis\Transformer;
use Spp\Compiler\IR\Program;
use Spp\Compiler\IR\Validator;
use Spp\Compiler\Source\ParserAdapter;
use Spp\Compiler\Source\SourceFile;
use Spp\Compiler\Source\SourceLoader;
use Spp\Compiler\Source\SourceRange;
use Throwable;

final class Compiler
{
    public function __construct(private readonly NativePolicy $policy = new NativePolicy())
    {
    }

    /** @param list<string> $paths */
    public function compileFiles(string $root, array $paths): Program
    {
        return $this->compile((new SourceLoader())->load($root, $paths));
    }

    /** @param list<SourceFile> $sources */
    public function compile(array $sources): Program
    {
        if (PHP_INT_SIZE !== 8) {
            throw SourceLoader::fail(DiagnosticCode::Source, 'The initial compiler profile needs 64-bit PHP.');
        }
        if ($sources === [] || count($sources) > SourceLoader::MAX_FILES) {
            throw SourceLoader::fail(DiagnosticCode::Limit, 'Select between 1 and ' . SourceLoader::MAX_FILES . ' source files.');
        }
        $files = [];
        $total = 0;
        foreach ($sources as $source) {
            if (!$source instanceof SourceFile || isset($files[$source->path])) {
                throw SourceLoader::fail(DiagnosticCode::Source, 'Provide each named source file exactly once.');
            }
            $total += strlen($source->contents);
            if ($total > SourceLoader::MAX_TOTAL_BYTES) {
                throw SourceLoader::fail(DiagnosticCode::Limit, 'The selected sources exceed the compiler byte budget.', $source->path);
            }
            $files[$source->path] = $source;
        }
        ksort($files, SORT_STRING);
        $registry = new FeatureRegistry();
        $parser = new ParserAdapter();
        $syntax = new SyntaxAnalyzer($registry);
        $parsed = [];
        $diagnostics = [];
        try {
            foreach ($files as $source) {
                try {
                    $ast = $parser->parse($source);
                    $errors = $syntax->inspect($ast);
                    if ($errors === []) {
                        $parsed[] = $parser->normalize($ast);
                    } else {
                        array_push($diagnostics, ...$errors);
                    }
                } catch (CompilationException $failure) {
                    array_push($diagnostics, ...$failure->diagnostics);
                }
                if (count($diagnostics) >= 50) {
                    break;
                }
            }
            if ($diagnostics !== []) {
                throw new CompilationException(array_slice($diagnostics, 0, 50));
            }
            $checked = (new Analyzer($registry, $this->policy))->analyze($parsed);
            $program = (new Transformer())->lower($checked);
            (new Validator($this->policy))->validate($program);
            return $program;
        } catch (CompilationException $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new CompilationException([new Diagnostic(
                DiagnosticCode::Internal,
                'The compiler could not finish this source set.',
                SourceRange::file('<input>'),
                'source',
                'An internal parser or compiler invariant failed.',
                'Report the compiler version and a minimal source fixture.',
            )]);
        }
    }
}
