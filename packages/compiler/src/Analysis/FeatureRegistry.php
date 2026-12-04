<?php
declare(strict_types=1);

namespace Spp\Compiler\Analysis;

enum FeatureStatus: string
{
    case Supported = 'SUPPORTED';
    case Limited = 'LIMITED';
    case Unsupported = 'UNSUPPORTED';
    case Deferred = 'DEFERRED';
}

final readonly class Feature
{
    /** @param list<string> $syntaxForms @param list<string> $dependencies @param list<string> $tests */
    public function __construct(
        public string $id,
        public FeatureStatus $status,
        public array $syntaxForms,
        public string $constraints,
        public string $phpVersion,
        public array $dependencies,
        public array $tests,
    ) {
    }

    public function accepted(): bool
    {
        return $this->status === FeatureStatus::Supported || $this->status === FeatureStatus::Limited;
    }
}

final class FeatureRegistry
{
    /** @var array<string, Feature> */
    private array $features = [];

    /** @var array<string, Feature> */
    private array $forms = [];

    public function __construct()
    {
        $this->define('source', FeatureStatus::Limited, ['Stmt_Declare', 'DeclareItem', 'Stmt_Nop', 'Name', 'Name_FullyQualified', 'Name_Relative', 'Identifier', 'VarLikeIdentifier'], 'Use a standard PHP opening tag, an optional leading strict-types directive, and one named namespace.', ['parser']);
        $this->define('namespace', FeatureStatus::Limited, ['Stmt_Namespace', 'Stmt_Use', 'UseItem'], 'Use one named namespace per file and ordinary class or function imports.', ['name-resolution', 'declaration-linking']);
        $this->define('function', FeatureStatus::Limited, ['Stmt_Function', 'Expr_FuncCall', 'Arg'], 'Use statically resolved, nonrecursive calls with exact positional arity and types.', ['declaration-linking', 'call-graph']);
        $this->define('class', FeatureStatus::Limited, ['Stmt_Class', 'Expr_New'], 'Use selected concrete classes with an explicit constructor and statically bound instance dispatch.', ['declaration-linking', 'definite-initialization']);
        $this->define('method', FeatureStatus::Limited, ['Stmt_ClassMethod', 'Expr_MethodCall'], 'Use public instance methods on a proven receiver. Call constructors through construction.', ['class', 'call-graph']);
        $this->define('constructor', FeatureStatus::Limited, [], 'Initialize every instance property on each normal exit. Constructor bodies cannot invoke calls or construct objects.', ['class', 'flow']);
        $this->define('property', FeatureStatus::Limited, ['Stmt_Property', 'PropertyItem', 'Expr_PropertyFetch'], 'Use declared private instance properties typed string or Closure, without defaults.', ['class', 'constructor', 'closure']);
        $this->define('type', FeatureStatus::Limited, ['Param'], 'Declare scalar or closed array parameters and returns, or a void return. Use required value parameters.', ['flow']);
        $this->define('literal.keyword', FeatureStatus::Supported, ['Expr_ConstFetch'], 'Use the unqualified or fully qualified true, false and null literals.', ['typed-ir']);
        $this->define('literal.scalar', FeatureStatus::Limited, ['Scalar_Int', 'Scalar_String', 'Expr_UnaryMinus'], 'Use byte strings and signed 64-bit integer literals with integer literal negation.', ['typed-ir'], 'PHP 8.0. Explicit 0o octal syntax requires PHP 8.1 and is excluded.');
        $this->define('local', FeatureStatus::Limited, ['Expr_Variable', 'Expr_Assign'], 'Use named initialized locals and standalone assignments. PHP superglobals are excluded.', ['flow']);
        $this->define('operator', FeatureStatus::Limited, [
            'Expr_BooleanNot', 'Expr_Ternary', 'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalAnd',
            'Expr_BinaryOp_LogicalOr', 'Expr_BinaryOp_Identical', 'Expr_BinaryOp_NotIdentical', 'Expr_BinaryOp_Concat',
            'Expr_BinaryOp_Plus', 'Expr_BinaryOp_Minus', 'Expr_BinaryOp_Mul',
        ], 'Use closed PHP values for logical operations and ternary conditions. Ternary arms must have the same closed type. Other supported operations include strict identity or inequality, string concatenation, and integer arithmetic with a proven signed result.', ['flow', 'integer-range-proof'], 'PHP 8.0 on a 64-bit host.');
        $this->define('list', FeatureStatus::Limited, ['Expr_Array', 'ArrayItem', 'Expr_ArrayDimFetch'], 'Use unkeyed closed lists and statically proven present integer offsets.', ['flow']);
        $this->define('flow', FeatureStatus::Limited, ['Stmt_Block', 'Stmt_If', 'Stmt_ElseIf', 'Stmt_Else', 'Stmt_Expression', 'Stmt_Return'], 'Use closed PHP values in if/elseif conditions and typed returns. Each join keeps facts proven on every incoming path.', ['typed-ir']);
        $this->define('closure', FeatureStatus::Limited, ['Expr_Closure', 'ClosureUse'], 'Use static closures with explicit by-value string captures and approved WordPress callback shapes.', ['callback', 'flow']);
        $this->define('callback', FeatureStatus::Limited, [], 'Use an approved static closure or an exact-spelling [$this, method] argument at an approved hook.', ['native-import', 'closure']);
        $this->define('native-import', FeatureStatus::Limited, [], 'Use an explicitly resolved, policy-enabled WordPress capability with its approved hook and argument shape.', ['name-resolution', 'product-policy']);
        $this->define('exception', FeatureStatus::Limited, ['Expr_Throw'], 'Throw a configured literal InvalidArgumentException from a constructor.', ['constructor', 'product-policy']);
        $this->define('interface', FeatureStatus::Deferred, ['Stmt_Interface'], 'Interfaces require a contract for conformance and variance.');
        $this->define('trait', FeatureStatus::Deferred, ['Stmt_Trait', 'Stmt_TraitUse', 'Stmt_TraitUseAdaptation_Alias', 'Stmt_TraitUseAdaptation_Precedence'], 'Trait composition and adaptations require separate lowering.');
        $this->define('inheritance', FeatureStatus::Deferred, [], 'Class inheritance and self, parent, or late static binding are outside this profile.');
        $this->define('static-member', FeatureStatus::Deferred, ['Expr_StaticCall', 'Expr_StaticPropertyFetch'], 'Static member state and dispatch are outside this profile.');
        $this->define('magic-method', FeatureStatus::Deferred, [], 'Magic methods require separate dispatch and lifetime rules.');
        $this->define('compound-type', FeatureStatus::Deferred, ['NullableType', 'UnionType', 'IntersectionType'], 'Use a supported single type.', [], 'Intersection types require PHP 8.1. DNF types require PHP 8.2.');
        $this->define('other-literal', FeatureStatus::Deferred, ['Scalar_Float', 'Scalar_InterpolatedString'], 'Float values and interpolated strings have no Phase 1 IR form.');
        $this->define('constant', FeatureStatus::Deferred, ['Stmt_Const'], 'File-scope constants are outside the current profile.');
        $this->define('class-constant', FeatureStatus::Limited, ['Stmt_ClassConst', 'Const', 'Expr_ClassConstFetch'], 'Use literal public class constants and resolve their names at build time.', ['declaration-linking', 'typed-ir']);
        $this->define('loop', FeatureStatus::Deferred, ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Break', 'Stmt_Continue', 'Stmt_Goto', 'Stmt_Label'], 'Use forward conditional flow in the protected code.');
        $this->define('selection', FeatureStatus::Deferred, ['Stmt_Switch', 'Stmt_Case', 'Expr_Match', 'MatchArm'], 'Use if/elseif/else on a proven boolean.');
        $this->define('arrow', FeatureStatus::Deferred, ['Expr_ArrowFunction'], 'Use an approved static closure with explicit captures.');
        $this->define('exception-region', FeatureStatus::Deferred, ['Stmt_TryCatch', 'Stmt_Catch', 'Stmt_Finally'], 'Exception regions have no Phase 1 IR form.');
        $this->define('generator', FeatureStatus::Deferred, ['Expr_Yield', 'Expr_YieldFrom'], 'Generator state is outside the initial profile.');
        $this->define('enum', FeatureStatus::Deferred, ['Stmt_Enum', 'Stmt_EnumCase'], 'Enum descriptors require a separate design.', [], 'Enums require PHP 8.1.');
        $this->define('attribute', FeatureStatus::Deferred, ['AttributeGroup', 'Attribute'], 'Attribute metadata has no Phase 1 IR form.');
        $this->define('anonymous-class', FeatureStatus::Deferred, [], 'Declare a named concrete class.');
        $this->define('reference', FeatureStatus::Unsupported, ['Expr_AssignRef'], 'References and by-reference bindings would violate the protected value model.');
        $this->define('dynamic-call', FeatureStatus::Unsupported, ['VariadicPlaceholder', 'Expr_NullsafeMethodCall'], 'Use a direct call to a declared callable.');
        $this->define('dynamic-property', FeatureStatus::Unsupported, ['Expr_NullsafePropertyFetch', 'PropertyHook'], 'Use a literal declared property with ordinary access.', [], 'Property hooks require PHP 8.4.');
        $this->define('dynamic-variable', FeatureStatus::Unsupported, [], 'Use a literal local variable name.');
        $this->define('source-execution', FeatureStatus::Unsupported, ['Expr_Include', 'Expr_Eval'], 'Select ordinary source files and replace dynamic source with declared code.');
        $this->define('reflection', FeatureStatus::Unsupported, [], 'Reflection is outside the protected object and import contracts.');
        $this->define('outside-profile', FeatureStatus::Unsupported, [], 'This syntax has no lowering in the Phase 1 profile.');
    }

    /** @return array<string, Feature> */
    public function all(): array
    {
        return $this->features;
    }

    public function get(string $id): Feature
    {
        return $this->features[$id];
    }

    public function forAst(string $form): Feature
    {
        return $this->forms[$form] ?? $this->features['outside-profile'];
    }

    /** @param list<string> $forms @param list<string> $dependencies */
    private function define(
        string $id,
        FeatureStatus $status,
        array $forms,
        string $constraints,
        array $dependencies = [],
        string $version = 'The source profile targets PHP 8.0.',
    ): void {
        $feature = new Feature($id, $status, $forms, $constraints, $version, $dependencies, ['tests/compiler/run.php']);
        $this->features[$id] = $feature;
        foreach ($forms as $form) {
            $this->forms[$form] = $feature;
        }
    }
}
