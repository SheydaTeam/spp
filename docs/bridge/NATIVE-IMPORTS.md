# Native imports

SPB 1.0 defines native operations in the capability registry from ADR 005, incorporated by ADR 004. The optional `IMPT` section carries a little-endian `u16` count followed by unique, ascending `u16` capability IDs. A native instruction references an index in this table. The registry supplies the native symbol, arity, callback signature, and result type. [ADR 004](../architecture/ADR/ADR-004-bytecode-and-validation.md) · [Capability registry](../architecture/ADR/ADR-005-native-bridge-and-wordpress.md#imports)

| ID | Approved operation | Call and result |
| --- | --- | --- |
| 1 | WordPress `add_filter` | Filter name, instance method, integer priority, accepted count 2 → `bool`. |
| 2 | WordPress `remove_filter` | Filter name, instance method, integer priority → `bool`. |
| 3 | WordPress `add_action` | Action name, static closure, integer priority, accepted count 0 → `bool`. |
| 4 | WordPress `remove_action` | Action name, static closure, integer priority → `bool`. |
| 5 | WordPress `do_action` | Action name and one string argument → `void`. |
| 6 | Approved `InvalidArgumentException` construction | A policy-listed literal message, used by `THROW` in the approved constructor form. |
| 7 | WordPress `delete_transient` | One policy-listed transient name → `bool`. |

The package reader verifies the signature before decoding the import table. The bytecode verifier checks declaration and use, capability policy, argument count, literal names, and callable shape. Unknown IDs, missing table entries, and disabled capabilities produce `SPP_BYTECODE`. The runtime probes every required host operation before making a module available. An absent host symbol produces `SPP_NATIVE_UNAVAILABLE`.

Pass a trusted `ImportPolicy` to the module configuration and to the request's `WordPressDispatcher`. Policy lists permitted literal names per operation and approved exception messages. Configure `delete_transient` with its exact allowed transient names. The VM checks each call against the verified module. The dispatcher checks host availability, policy, types, and shape before calling a fixed WordPress function. Arguments reach that function in positional order. Bytecode supplies hook data and opaque callback handles for callback operations.

An unexpected throwable from a WordPress call becomes `SPP_NATIVE_FAILURE` with no underlying message or retained cause. A reentrant protected call can propagate its stable runtime error code. An approved constructor throw at a trusted entry produces `InvalidArgumentException` with the configured public message. Effects that occurred before failure can persist in WordPress. The bootstrap can close the request runtime to remove its tracked hook registrations. See the [runtime error model](../runtime/ERROR-MODEL.md).
