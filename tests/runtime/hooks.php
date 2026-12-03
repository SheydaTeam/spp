<?php
// Controlled host used by both the native and protected fixture. PHP's weak call site is intentional.

use Spp\Runtime\CallbackHandle;
use Spp\Runtime\NativeDispatcher;
use Spp\Runtime\Runtime;

final class FixtureHooks implements NativeDispatcher
{
    public static FixtureHooks $native;
    public ?Runtime $runtime = null;
    public ?Closure $observer = null;
    public ?string $fault = null;
    public int $probes = 0;
    public array $observed = [];
    private array $hooks = [];

    public function supports(int $capability): bool
    {
        ++$this->probes;
        return $capability >= 1 && $capability <= 5;
    }

    public function dispatch(int $capability, array $arguments): mixed
    {
        if ($this->fault === 'throw') {
            throw new RuntimeException('Sensitive native detail');
        }
        if ($this->fault === 'type') {
            return 1;
        }
        return match ($capability) {
            1, 3 => $this->add(...$arguments),
            2, 4 => $this->remove(...$arguments),
            5 => $this->action(...$arguments),
        };
    }

    public function add(string $hook, mixed $callback, int $priority, int $accepted): bool
    {
        $this->hooks[$hook][$priority][$this->identity($callback)] = [$callback, $accepted];
        return true;
    }

    public function remove(string $hook, mixed $callback, int $priority): bool
    {
        $key = $this->identity($callback);
        if (!isset($this->hooks[$hook][$priority][$key])) {
            return false;
        }
        unset($this->hooks[$hook][$priority][$key]);
        return true;
    }

    public function action(string $hook, mixed ...$args): mixed
    {
        if ($hook === 'spp_poc_labels_refreshed') {
            $this->observed[] = $args[0];
            if ($this->observer !== null) {
                ($this->observer)();
            }
        }
        foreach ($this->groups($hook) as $group) {
            foreach ($group as [$callback, $accepted]) {
                if ($callback instanceof CallbackHandle) {
                    $this->runtime->invokeCallback($callback, array_slice($args, 0, $accepted));
                } else {
                    $callback(...array_slice($args, 0, $accepted));
                }
            }
        }
        return null;
    }

    public function filter(string $hook, mixed $value, string $original): mixed
    {
        foreach ($this->groups($hook) as $group) {
            foreach ($group as [$callback]) {
                if ($callback instanceof CallbackHandle) {
                    $invoke = function (string $text, string $source) use ($callback): string {
                        return $this->runtime->invokeCallback($callback, [$text, $source]);
                    };
                    $value = $invoke($value, $original);
                } else {
                    $value = $callback($value, $original);
                }
            }
        }
        return $value;
    }

    public function count(string $hook): int
    {
        return array_sum(array_map('count', $this->groups($hook)));
    }

    private function groups(string $hook): array
    {
        $groups = $this->hooks[$hook] ?? [];
        ksort($groups, SORT_NUMERIC);
        return $groups;
    }

    private function identity(mixed $callback): string
    {
        return is_array($callback)
            ? spl_object_id($callback[0]) . ':' . $callback[1]
            : (string) spl_object_id($callback);
    }
}

function add_filter(string $hook, mixed $callback, int $priority, int $accepted): bool
{
    return FixtureHooks::$native->add($hook, $callback, $priority, $accepted);
}
function add_action(string $hook, mixed $callback, int $priority, int $accepted): bool
{
    return FixtureHooks::$native->add($hook, $callback, $priority, $accepted);
}
function remove_filter(string $hook, mixed $callback, int $priority): bool
{
    return FixtureHooks::$native->remove($hook, $callback, $priority);
}
function remove_action(string $hook, mixed $callback, int $priority): bool
{
    return FixtureHooks::$native->remove($hook, $callback, $priority);
}
function do_action(string $hook, mixed ...$args): void
{
    FixtureHooks::$native->action($hook, ...$args);
}
