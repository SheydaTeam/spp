<?php
declare(strict_types=1);

namespace Spp\Build;

use InvalidArgumentException;
use Spp\Compiler\NativePolicy;
use Spp\Format\Capability;
use Spp\Format\Spb\Identifier;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\Range;
use Spp\Format\Spb\Uuid;
use Spp\Format\Spb\Version;

final class BuildInputError extends InvalidArgumentException {}

final readonly class BuildConfig
{
    public const FORMAT = 'spb-1.0';
    public const COMPILER_VERSION = '0.6.0';

    private function __construct(
        public string $moduleId,
        public string $keyId,
        public Manifest $manifest,
        public NativePolicy $nativePolicy,
    ) {
    }

    public static function fromArray(array $data): self
    {
        self::fields($data, ['target', 'productId', 'moduleId', 'buildId', 'uuid', 'keyId', 'runtimeMin',
            'runtimeMax', 'phpMin', 'phpMax', 'hooks', 'exceptionMessages']);
        if (self::string($data, 'target', self::FORMAT) !== self::FORMAT) {
            throw new BuildInputError('Select the supported spb-1.0 target.');
        }
        try {
            $module = self::string($data, 'moduleId');
            $key = self::string($data, 'keyId');
            Identifier::check($module);
            Identifier::check($key);
            $manifest = new Manifest(
                self::string($data, 'productId'),
                Uuid::parse(self::string($data, 'uuid')),
                new Range(Version::parse(self::string($data, 'runtimeMin', '1.0.0')),
                    Version::parse(self::string($data, 'runtimeMax', '1.0.0'))),
                Range::php(Version::parse(self::string($data, 'phpMin', '8.0.0')),
                    Version::parse(self::string($data, 'phpMax', '8.5.65535'))),
                Version::parse(self::COMPILER_VERSION),
                self::string($data, 'buildId'),
            );
        } catch (PackageError) {
            throw new BuildInputError('Use valid SPB identifiers, a canonical v4 UUID, and supported version ranges.');
        }
        $hooks = array_key_exists('hooks', $data) ? $data['hooks'] : [];
        $messages = array_key_exists('exceptionMessages', $data) ? $data['exceptionMessages'] : [];
        if (!is_array($hooks) || !is_array($messages)) {
            throw new BuildInputError('Supply a hook policy map and a list of approved exception messages.');
        }
        $approved = array_column(array_diff_key(Capability::TABLE, [Capability::EXCEPTION => true]), 0);
        $policyHooks = [];
        foreach ($hooks as $name => $names) {
            if (!in_array($name, $approved, true) || !is_array($names)) {
                throw new BuildInputError('The hook policy must use approved capability names.');
            }
            $policyHooks[$name] = self::policyStrings($names);
        }
        return new self($module, $key, $manifest, new NativePolicy($policyHooks, self::policyStrings($messages)));
    }

    public function packagePath(): string
    {
        return 'spp/' . $this->moduleId . '.spb';
    }

    /** @internal Derive an independent module from validated product settings. */
    public function forModule(string $id, string $uuid): self
    {
        Identifier::check($id);
        $base = $this->manifest;
        return new self($id, $this->keyId, new Manifest(
            $base->productId(), $uuid, $base->runtime(), $base->php(), $base->compiler(), $base->buildId(),
        ), $this->nativePolicy);
    }

    private static function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw new BuildInputError('The configuration contains an unsupported field.');
        }
    }

    private static function string(array $data, string $field, ?string $default = null): string
    {
        $value = array_key_exists($field, $data) ? $data[$field] : $default;
        if (!is_string($value) || $value === '') {
            throw new BuildInputError('Provide a nonempty string for ' . $field . '.');
        }
        return $value;
    }

    /** @return list<string> */
    private static function policyStrings(array $values): array
    {
        if (!array_is_list($values) || count($values) > 64) {
            throw new BuildInputError('Each policy list may contain up to 64 strings.');
        }
        $copy = [];
        foreach ($values as $value) {
            if (!is_string($value) || $value === '' || strlen($value) > 255 || preg_match('//u', $value) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new BuildInputError('Use nonempty UTF-8 policy strings of up to 255 bytes without control characters.');
            }
            $copy[] = $value;
        }
        return $copy;
    }
}
