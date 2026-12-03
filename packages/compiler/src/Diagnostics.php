<?php
declare(strict_types=1);

namespace Spp\Compiler;

use RuntimeException;
use Spp\Compiler\Source\SourceRange;

enum DiagnosticCode: string
{
    case Source = 'SPP_C_SOURCE';
    case Limit = 'SPP_C_LIMIT';
    case Syntax = 'SPP_C_SYNTAX';
    case UnsupportedSyntax = 'SPP_C_UNSUPPORTED_SYNTAX';
    case UnsupportedSemantics = 'SPP_C_UNSUPPORTED_SEMANTICS';
    case Declaration = 'SPP_C_DECLARATION';
    case InvalidIr = 'SPP_C_IR';
    case Bytecode = 'SPP_C_BYTECODE';
    case Internal = 'SPP_C_INTERNAL';
}

final readonly class Diagnostic
{
    public string $severity;

    public function __construct(
        public DiagnosticCode $code,
        public string $message,
        public SourceRange $location,
        public string $featureId,
        public string $explanation,
        public ?string $suggestion = null,
    ) {
        $this->severity = 'error';
    }
}

final class CompilationException extends RuntimeException
{
    /** @param non-empty-list<Diagnostic> $diagnostics */
    public function __construct(public readonly array $diagnostics)
    {
        parent::__construct($diagnostics[0]->message);
    }
}
