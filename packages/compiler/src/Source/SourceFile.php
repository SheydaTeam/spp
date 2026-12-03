<?php
declare(strict_types=1);

namespace Spp\Compiler\Source;

use InvalidArgumentException;

final readonly class SourceFile
{
    /** @var non-empty-list<int> */
    private array $lineStarts;

    public function __construct(public string $path, public string $contents)
    {
        if (!self::isRelativePath($path)) {
            throw new InvalidArgumentException('Expected a normalized product-relative source path.');
        }
        $lineStarts = [0];
        $offset = 0;
        $length = strlen($contents);
        while (($offset += strcspn($contents, "\r\n", $offset)) < $length) {
            $offset += substr($contents, $offset, 2) === "\r\n" ? 2 : 1;
            $lineStarts[] = $offset;
        }
        $this->lineStarts = $lineStarts;
    }

    public static function isRelativePath(string $path): bool
    {
        if (preg_match('//u', $path) !== 1 || strpbrk($path, "\\:\0") !== false) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if (in_array($part, ['', '.', '..'], true)) {
                return false;
            }
        }
        return true;
    }

    /** The end offset is exclusive. PHP-Parser reports inclusive AST end offsets. */
    public function range(?int $start, ?int $end, ?int $startLine = null, ?int $endLine = null): SourceRange
    {
        if ($start === null || $end === null || $start < 0 || $end < $start || $end > strlen($this->contents)) {
            return new SourceRange($this->path, null, null, $startLine, null, $endLine ?? $startLine, null);
        }
        [$startLine, $startColumn] = $this->position($start);
        [$endLine, $endColumn] = $this->position($end);
        return new SourceRange($this->path, $start, $end, $startLine, $startColumn, $endLine, $endColumn);
    }

    /** @return array{int, int} */
    private function position(int $offset): array
    {
        $low = 0;
        $high = count($this->lineStarts);
        while ($high - $low > 1) {
            $mid = intdiv($high + $low, 2);
            if ($this->lineStarts[$mid] <= $offset) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }
        return [$low + 1, $offset - $this->lineStarts[$low] + 1];
    }
}
