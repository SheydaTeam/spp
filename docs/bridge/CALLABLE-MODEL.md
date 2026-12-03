# Callable model

The verifier accepts two callback forms at the WordPress boundary.

| Protected form | Native wrapper | Identity |
| --- | --- | --- |
| Literal public instance method on `$this` | `function (string $value, string $original): string` | Owning module, protected instance, and function index. |
| Static closure with explicit by-value string captures | `function (): void` | Each executed closure creation produces its own identity and captures. |

The VM resolves each callback to an opaque request-owned handle. The dispatcher associates a native closure with that handle for as long as tracked hook registrations need it. Repeated registration and removal of a live callback use the same native closure. Registrations are tracked by hook, priority, and wrapper. Removing a callback at one priority preserves registrations at other priorities. The dispatcher releases the wrapper when the last tracked binding is removed. Runtime close removes remaining bindings and releases request-owned state.

WordPress sets argument order and accepted counts. PHP binds arguments to the native wrapper, including weak string coercion from WordPress's calling code. The wrapper forwards the resulting values to the protected function and returns the protected string for filters. Captures stay in the VM's closure state.

A callback entered synchronously from another protected call shares the active execution budget. A later callback starts a fresh budget. Wrapper allocation is charged to the active root. The dispatcher caps wrappers and registrations at 256 each per request and accepts lower trusted limits. If native code removes a hook outside the dispatcher, it may continue to count toward the limit until the corresponding bridge removal or request close.
