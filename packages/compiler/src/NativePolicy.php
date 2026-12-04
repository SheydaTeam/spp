<?php
declare(strict_types=1);

namespace Spp\Compiler;

use Spp\Compiler\IR\NativeCapability;
use Spp\Format\ImportPolicy;

final readonly class NativePolicy
{
    /** @param array<string, list<string>> $hooks @param list<string> $exceptionMessages */
    public function __construct(private array $hooks = [], private array $exceptionMessages = [])
    {
    }

    public static function wordPressReference(): self
    {
        return new self([
            NativeCapability::AddFilter->value => ['gettext_spp-poc'],
            NativeCapability::RemoveFilter->value => ['gettext_spp-poc'],
            NativeCapability::AddAction->value => ['spp_poc_refresh_labels'],
            NativeCapability::RemoveAction->value => ['spp_poc_refresh_labels'],
            NativeCapability::DispatchAction->value => ['spp_poc_labels_refreshed'],
        ], ['The label prefix must be non-empty.']);
    }

    public function permitsHook(NativeCapability $capability, string $hook): bool
    {
        return in_array($hook, $this->hooks[$capability->value] ?? [], true);
    }

    public function permitsException(string $message): bool
    {
        return in_array($message, $this->exceptionMessages, true);
    }

    public function bytecodePolicy(): ImportPolicy
    {
        return new ImportPolicy($this->hooks, $this->exceptionMessages);
    }

    /** @internal @return array{array<string, list<string>>, list<string>} */
    public function configuration(): array
    {
        return [$this->hooks, $this->exceptionMessages];
    }
}
