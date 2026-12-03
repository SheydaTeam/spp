<?php
declare(strict_types=1);

namespace Spp\Runtime;

interface NativeDispatcher
{
    public function supports(int $capability): bool;

    /** @param list<string|int|bool|CallbackHandle> $arguments */
    public function dispatch(int $capability, array $arguments): mixed;
}

/** Opaque tokens resolved only in the owning runtime's request registry. */
final class CallbackHandle {}
final class InstanceHandle {}
