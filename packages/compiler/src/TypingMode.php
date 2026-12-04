<?php
declare(strict_types=1);

namespace Spp\Compiler;

enum TypingMode: string
{
    case Weak = 'weak';
    case Strict = 'strict';

    public function isWeak(): bool
    {
        return $this === self::Weak;
    }
}
