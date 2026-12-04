<?php
declare(strict_types=1);

namespace Spp\Format\Spb;

use RuntimeException;
use Spp\Format\ImportPolicy;

final class PackageError extends RuntimeException
{
    public const FORMAT = 'SPP_FORMAT';
    public const LIMIT = 'SPP_LIMIT';
    public const DIGEST = 'SPP_DIGEST';
    public const SIGNATURE = 'SPP_SIGNATURE';
    public const CRYPTO = 'SPP_CRYPTO_UNAVAILABLE';
    public const COMPATIBILITY = 'SPP_COMPATIBILITY';
    public const BYTECODE = 'SPP_BYTECODE';
    public const IO = 'SPP_PACKAGE_IO';
    public const SIGNING = 'SPP_SIGNING';

    /** @param array<string, string> $authenticated */
    public function __construct(private string $errorCode, string $message, private array $authenticated = [])
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string, string> */
    public function authenticatedContext(): array
    {
        return $this->authenticated;
    }
}

final class Version
{
    public function __construct(private int $major, private int $minor, private int $patch)
    {
        foreach ($this->parts() as $part) {
            if ($part < 0 || $part > 0xffff) {
                throw new PackageError(PackageError::FORMAT, 'Version component exceeds its wire width.');
            }
        }
    }

    /** @return array{int, int, int} */
    public function parts(): array
    {
        return [$this->major, $this->minor, $this->patch];
    }

    public function compare(self $other): int
    {
        return $this->parts() <=> $other->parts();
    }

    public function __toString(): string
    {
        return implode('.', $this->parts());
    }

    public static function host(): self
    {
        return new self(PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION);
    }

    public static function parse(string $text): self
    {
        if (!preg_match('/\A(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\z/D', $text, $parts)) {
            throw new PackageError(PackageError::FORMAT, 'Expected a three-component numeric version.');
        }
        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }
}

final class Range
{
    public function __construct(private Version $minimum, private Version $maximum)
    {
        if ($minimum->compare($maximum) > 0) {
            throw new PackageError(PackageError::FORMAT, 'Version range is reversed.');
        }
    }

    public function minimum(): Version
    {
        return $this->minimum;
    }

    public function maximum(): Version
    {
        return $this->maximum;
    }

    public function contains(Version $version): bool
    {
        return $this->minimum->compare($version) <= 0 && $this->maximum->compare($version) >= 0;
    }

    public static function php(Version $minimum, Version $maximum): self
    {
        [$minMajor, $minMinor, $minPatch] = $minimum->parts();
        [$maxMajor, $maxMinor, $maxPatch] = $maximum->parts();
        if ($minMajor !== 8 || $minMinor > 5 || $minPatch !== 0
            || $maxMajor !== 8 || $maxMinor > 5 || $maxPatch !== 0xffff) {
            throw new PackageError(PackageError::FORMAT, 'SPB 1.0 PHP ranges must use whole minors 8.0 through 8.5.');
        }
        return new self($minimum, $maximum);
    }
}

final class Identifier
{
    public static function valid(string $value): bool
    {
        return preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/D', $value) === 1;
    }

    public static function check(string $value): void
    {
        if (!self::valid($value)) {
            throw new PackageError(PackageError::FORMAT, 'Invalid SPB identifier.');
        }
    }
}

final class Uuid
{
    public static function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return $bytes;
    }

    public static function check(string $bytes): void
    {
        if (strlen($bytes) !== 16 || (ord($bytes[6]) & 0xf0) !== 0x40 || (ord($bytes[8]) & 0xc0) !== 0x80) {
            throw new PackageError(PackageError::FORMAT, 'Invalid package UUID.');
        }
    }

    public static function parse(string $text): string
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/D', $text)) {
            throw new PackageError(PackageError::FORMAT, 'Expected a canonical version 4 UUID.');
        }
        $bytes = hex2bin(str_replace('-', '', $text));
        self::check($bytes);
        return $bytes;
    }

    public static function format(string $bytes): string
    {
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}

final class Manifest
{
    public function __construct(
        private string $productId,
        private string $uuid,
        private Range $runtime,
        private Range $php,
        private Version $compiler,
        private string $buildId,
    ) {
        Identifier::check($productId);
        Identifier::check($buildId);
        Uuid::check($uuid);
        Range::php($php->minimum(), $php->maximum());
    }

    public function productId(): string { return $this->productId; }
    public function uuid(): string { return $this->uuid; }
    public function runtime(): Range { return $this->runtime; }
    public function php(): Range { return $this->php; }
    public function compiler(): Version { return $this->compiler; }
    public function buildId(): string { return $this->buildId; }
}

final class Limits
{
    public const MAX_PACKAGE = 8_388_608;
    public const MAX_SECTION = 4_194_304;
    public const MAX_META = 1_024;
    public const MAX_SECTIONS = 8;

    public function __construct(private int $package = self::MAX_PACKAGE, private int $section = self::MAX_SECTION)
    {
        if ($package <= 0 || $package > self::MAX_PACKAGE || $section <= 0 || $section > self::MAX_SECTION) {
            throw new PackageError(PackageError::LIMIT, 'Invalid configured SPB size limits.');
        }
    }

    public function package(): int { return $this->package; }

    public function section(int $type): int
    {
        return $type === Section::META ? min($this->section, self::MAX_META) : $this->section;
    }
}

final class Section
{
    public const META = 1;
    public const SIGN = 10;
    public const NAMES = [
        self::META => 'META', 2 => 'CONST', 3 => 'SYMB', 4 => 'CLAS', 5 => 'FUNC', 6 => 'CODE', 8 => 'IMPT',
        self::SIGN => 'SIGN',
    ];
    public const REQUIRED = [self::META, 2, 3, 5, 6, self::SIGN];
}

final class Keyring
{
    /** @var array<string, string> */
    private array $keys = [];

    /** @param array<string, string> $keys Trusted key IDs to raw 32-byte public keys. */
    public function __construct(private string $productId, array $keys)
    {
        Identifier::check($productId);
        if ($keys === [] || count($keys) > 8) {
            throw new PackageError(PackageError::SIGNATURE, 'A product keyring needs between one and eight keys.');
        }
        foreach ($keys as $id => $key) {
            Identifier::check((string) $id);
            if (!is_string($key) || strlen($key) !== 32) {
                throw new PackageError(PackageError::SIGNATURE, 'Invalid trusted public key.');
            }
            $this->keys[$id] = $key;
        }
    }

    public function productId(): string { return $this->productId; }

    /** @return array<string, string> */
    public function publicKeys(): array { return $this->keys; }

    public function publicKey(string $keyId): string
    {
        return $this->keys[$keyId] ?? throw new PackageError(PackageError::SIGNATURE, 'Unknown signing key.');
    }
}

final class ReadContext
{
    private Version $php;
    private ImportPolicy $imports;

    public function __construct(private Keyring $keys, private Version $runtime, ?Version $php = null, ?ImportPolicy $imports = null)
    {
        $this->php = $php ?? Version::host();
        $this->imports = $imports ?? new ImportPolicy();
    }

    public function keys(): Keyring { return $this->keys; }
    public function runtime(): Version { return $this->runtime; }
    public function php(): Version { return $this->php; }
    public function imports(): ImportPolicy { return $this->imports; }
}
