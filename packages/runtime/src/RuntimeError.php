<?php
declare(strict_types=1);

namespace Spp\Runtime;

use RuntimeException;

final class RuntimeError extends RuntimeException
{
    public const LIMIT = 'SPP_LIMIT';
    public const ENTRY = 'SPP_ENTRY';
    public const TYPE = 'SPP_TYPE';
    public const BYTECODE = 'SPP_BYTECODE';
    public const ARITHMETIC = 'SPP_ARITHMETIC';
    public const NATIVE_UNAVAILABLE = 'SPP_NATIVE_UNAVAILABLE';
    public const NATIVE_FAILURE = 'SPP_NATIVE_FAILURE';
    public const INTERNAL = 'SPP_INTERNAL';

    private const MESSAGES = [
        self::LIMIT => 'A protected execution resource limit was exceeded.',
        self::ENTRY => 'The requested protected entry or handle is unavailable.',
        self::TYPE => 'A protected value did not satisfy its type contract.',
        self::BYTECODE => 'Protected execution encountered invalid bytecode state.',
        self::ARITHMETIC => 'Protected integer arithmetic exceeded its allowed range.',
        self::NATIVE_UNAVAILABLE => 'A required native capability is unavailable.',
        self::NATIVE_FAILURE => 'A native capability failed.',
        self::INTERNAL => 'Protected execution could not complete.',
    ];

    /** @param array<string, int|string> $details */
    public function __construct(private string $errorCode, private array $details = [])
    {
        parent::__construct(self::MESSAGES[$errorCode] ?? 'The protected package could not be loaded.');
    }

    public function errorCode(): string { return $this->errorCode; }

    /** @return array<string, int|string> */
    public function details(): array { return $this->details; }

    /** @param array<string, int|string> $details */
    public function withDetails(array $details): self
    {
        return $this->details === [] ? new self($this->errorCode, $details) : $this;
    }
}
