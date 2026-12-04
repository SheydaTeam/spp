<?php
declare(strict_types=1);

namespace Spp\Runtime\Bridge;

use Closure;
use InvalidArgumentException;
use Spp\Format\Capability;
use Spp\Format\ImportPolicy;
use Spp\Runtime\CallbackHandle;
use Spp\Runtime\RequestNativeDispatcher;
use Spp\Runtime\Runtime;
use Spp\Runtime\RuntimeError;
use Throwable;
use WeakReference;

/** One entry owns the native closure and any hook/priority bindings the bridge installed. */
final class CallbackRegistration
{
    /** @var array<array-key, array<int, true>> */
    public array $hooks = [];

    public function __construct(public CallbackHandle $token, public Closure $wrapper)
    {
    }
}

final class WordPressDispatcher implements RequestNativeDispatcher
{
    /** @var array<int, CallbackRegistration> */
    private array $wrappers = [];
    private int $registrations = 0;
    private int $active = 0;
    private ?WeakReference $runtime = null;
    private bool $closed = false;

    public function __construct(
        private ImportPolicy $policy,
        private int $wrapperLimit = 256,
        private int $registrationLimit = 256,
    ) {
        if ($wrapperLimit < 1 || $wrapperLimit > 256 || $registrationLimit < 1 || $registrationLimit > 256) {
            throw new InvalidArgumentException('WordPress bridge limits must stay within the approved request caps.');
        }
    }

    public function attach(Runtime $runtime): void
    {
        if ($this->closed || $this->runtime !== null) {
            throw new RuntimeError(RuntimeError::ENTRY);
        }
        $this->runtime = WeakReference::create($runtime);
    }

    public function supports(int $capability): bool
    {
        if ($this->closed || $this->runtime?->get() === null || !$this->policy->enabled($capability)) {
            return false;
        }
        // IDs select fixed PHP calls. Package data never becomes a callable name.
        return match ($capability) {
            1 => function_exists('add_filter') && function_exists('remove_filter'),
            2 => function_exists('remove_filter'),
            3 => function_exists('add_action') && function_exists('remove_filter'),
            4 => function_exists('remove_action'),
            5 => function_exists('do_action'),
            Capability::DELETE_TRANSIENT => function_exists('delete_transient'),
            default => false,
        };
    }

    public function dispatch(int $capability, array $arguments): mixed
    {
        if (!$this->supports($capability)) {
            throw new RuntimeError(RuntimeError::NATIVE_UNAVAILABLE);
        }
        [, $arity, $shape] = Capability::TABLE[$capability];
        if (count($arguments) !== $arity || $arguments !== array_values($arguments)
            || !is_string($arguments[0]) || !$this->policy->hook($capability, $arguments[0])) {
            throw new RuntimeError(RuntimeError::TYPE);
        }
        $name = $arguments[0];
        ++$this->active;
        try {
            if ($capability === 5) {
                if (!is_string($arguments[1])) {
                    throw new RuntimeError(RuntimeError::TYPE);
                }
                \do_action($name, $arguments[1]);
                return null;
            }
            if ($capability === Capability::DELETE_TRANSIENT) {
                return \delete_transient($name);
            }
            $token = $arguments[1];
            $priority = $arguments[2];
            $accepted = $shape === 1 ? 0 : 2;
            if (!$token instanceof CallbackHandle || !is_int($priority)
                || $this->boundRuntime()->callbackShape($token) !== $shape
                || ($arity === 4 && $arguments[3] !== $accepted)) {
                throw new RuntimeError(RuntimeError::TYPE);
            }
            return $arity === 4
                ? $this->add($capability, $name, $token, $priority, $accepted, $shape)
                : $this->remove($capability, $name, $token, $priority);
        } finally {
            --$this->active;
        }
    }

    private function add(int $id, string $hook, CallbackHandle $token, int $priority, int $accepted, int $shape): bool
    {
        $key = spl_object_id($token);
        $entry = $this->wrappers[$key] ?? null;
        if (!isset($entry->hooks[$hook][$priority]) && $this->registrations >= $this->registrationLimit) {
            throw new RuntimeError(RuntimeError::LIMIT);
        }
        if ($entry === null) {
            if (count($this->wrappers) >= $this->wrapperLimit) {
                throw new RuntimeError(RuntimeError::LIMIT);
            }
            $this->boundRuntime()->reserveNativeCallback();
            $entry = $this->wrappers[$key] = new CallbackRegistration($token, $this->wrap($token, $shape));
        }
        $new = !isset($entry->hooks[$hook][$priority]);
        if ($new) {
            // Reserve the tuple before calling WordPress so cleanup can compensate even if it throws.
            $entry->hooks[$hook][$priority] = true;
            ++$this->registrations;
        }
        $registered = $id === 1
            ? \add_filter($hook, $entry->wrapper, $priority, $accepted)
            : \add_action($hook, $entry->wrapper, $priority, $accepted);
        if ($new && $registered === false) {
            $this->forget($key, $entry, $hook, $priority);
        }
        return $registered;
    }

    private function remove(int $id, string $hook, CallbackHandle $token, int $priority): bool
    {
        $key = spl_object_id($token);
        $entry = $this->wrappers[$key] ?? null;
        if ($entry === null) {
            return false;
        }
        $removed = $id === 2 ? \remove_filter($hook, $entry->wrapper, $priority) : \remove_action($hook, $entry->wrapper, $priority);
        $this->forget($key, $entry, $hook, $priority);
        return $removed;
    }

    private function forget(int $key, CallbackRegistration $entry, string $hook, int $priority): void
    {
        if (isset($entry->hooks[$hook][$priority])) {
            unset($entry->hooks[$hook][$priority]);
            --$this->registrations;
        }
        if (($entry->hooks[$hook] ?? []) === []) {
            unset($entry->hooks[$hook]);
        }
        if ($entry->hooks === []) {
            unset($this->wrappers[$key]);
        }
    }

    private function wrap(CallbackHandle $token, int $shape): Closure
    {
        if ($shape === 1) {
            return function () use ($token): void {
                $this->invoke($token, []);
            };
        }
        return function (string $value, string $original) use ($token): string {
            return $this->invoke($token, [$value, $original]);
        };
    }

    private function invoke(CallbackHandle $token, array $args): mixed
    {
        ++$this->active;
        try {
            return $this->boundRuntime()->invokeCallback($token, $args);
        } finally {
            --$this->active;
        }
    }

    private function boundRuntime(): Runtime
    {
        return $this->runtime?->get() ?? throw new RuntimeError(RuntimeError::ENTRY);
    }

    public function close(): void
    {
        if ($this->active !== 0) {
            throw new RuntimeError(RuntimeError::ENTRY);
        }
        $failed = false;
        foreach ($this->wrappers as $key => $entry) {
            foreach ($entry->hooks as $hook => $priorities) {
                foreach ($priorities as $priority => $unused) {
                    try {
                        // WordPress stores actions and filters in the same native registry.
                        \remove_filter((string) $hook, $entry->wrapper, $priority);
                        $this->forget($key, $entry, (string) $hook, $priority);
                    } catch (Throwable $error) {
                        $failed = true;
                    }
                }
            }
        }
        if ($failed) {
            throw new RuntimeError(RuntimeError::NATIVE_FAILURE);
        }
        $this->runtime = null;
        $this->closed = true;
    }

    private function __clone() {}

    public function __serialize(): array
    {
        throw new RuntimeError(RuntimeError::ENTRY);
    }

    public function __unserialize(array $data): void
    {
        throw new RuntimeError(RuntimeError::ENTRY);
    }
}
