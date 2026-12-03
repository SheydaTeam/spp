<?php
declare(strict_types=1);

namespace Spp\Compiler\Source;

use InvalidArgumentException;

final readonly class SourceRange
{
    public function __construct(
        public string $file,
        public ?int $startOffset,
        public ?int $endOffset,
        public ?int $startLine,
        public ?int $startColumn,
        public ?int $endLine,
        public ?int $endColumn,
    ) {
        if (
            $file === '' || preg_match('//u', $file) !== 1
            || ($startOffset === null) !== ($endOffset === null)
            || ($startOffset !== null && ($startOffset < 0 || $endOffset < $startOffset))
            || ($startLine === null) !== ($endLine === null)
            || ($startLine !== null && ($startLine < 1 || $endLine < $startLine))
            || ($startOffset !== null && ($startColumn === null || $endColumn === null))
            || ($startColumn === null) !== ($endColumn === null)
            || ($startColumn !== null && (
                $startLine === null || $startColumn < 1 || $endColumn < 1
                || ($startLine === $endLine && $endColumn < $startColumn)
            ))
        ) {
            throw new InvalidArgumentException('Invalid source range.');
        }
    }

    public static function file(string $file): self
    {
        return new self($file, null, null, null, null, null, null);
    }
}
